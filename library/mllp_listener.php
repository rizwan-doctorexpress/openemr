#!/usr/bin/env php
<?php

/**
 * MLLP Listener Daemon
 *
 * Long-running PHP CLI process that listens for inbound HL7 messages via MLLP protocol.
 * Routes messages by type (ORU, MDM, ADT, SIU, DFT) to appropriate handlers and
 * returns HL7 ACK responses.
 *
 * Usage:
 *   Start (foreground):
 *     docker exec development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
 *
 *   Start (background):
 *     docker exec -d development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
 *
 *   Stop:
 *     docker exec development-easy-openemr-1 pkill -f mllp_listener.php
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

// Bootstrap OpenEMR
$_GET['site'] = 'default';
$ignoreAuth = true;

$openemrRoot = dirname(__DIR__);
require_once($openemrRoot . '/interface/globals.php');

// CLI daemon has no web session — set session vars that code downstream expects.
// Use admin user (id=1) as the service account for MLLP-ingested documents.
if (empty($_SESSION['authUserID'])) {
    $_SESSION['authUserID'] = 1;
    $_SESSION['authUser'] = 'admin';
    $_SESSION['authProvider'] = 'Default';
}

use OpenEMR\Common\Logging\EventAuditLogger;

// Load handlers
require_once(__DIR__ . '/mllp_inbound_handlers.inc.php');
require_once($openemrRoot . '/interface/orders/receive_hl7_results.inc.php');

// ── Configuration ──────────────────────────────────────────────────────────

$enabled = !empty($GLOBALS['mllp_listener_enabled']);
$port = (int)($GLOBALS['mllp_listener_port'] ?? 6661);
$allowed_ips_str = trim($GLOBALS['mllp_listener_allowed_ips'] ?? '');
$allowed_ips = [];
if (!empty($allowed_ips_str)) {
    $allowed_ips = array_map('trim', explode(',', $allowed_ips_str));
}

if (!$enabled) {
    mllp_log("MLLP listener is disabled in Global Settings. Set 'mllp_listener_enabled' to enable.");
    exit(0);
}

if ($port < 1 || $port > 65535) {
    mllp_log("ERROR: Invalid port number: $port");
    exit(1);
}

// ── Signal Handling ────────────────────────────────────────────────────────

$running = true;

if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM, function () use (&$running) {
        mllp_log("Received SIGTERM, shutting down...");
        $running = false;
    });
    pcntl_signal(SIGINT, function () use (&$running) {
        mllp_log("Received SIGINT, shutting down...");
        $running = false;
    });
}

// ── Start Listening ────────────────────────────────────────────────────────

$errno = 0;
$errstr = '';
$server = @stream_socket_server("tcp://0.0.0.0:$port", $errno, $errstr);
if (!$server) {
    mllp_log("ERROR: Cannot start MLLP listener on port $port: $errstr ($errno)");
    exit(1);
}

stream_set_blocking($server, false);

mllp_log("=== OpenEMR MLLP Listener Started ===");
mllp_log("Listening on port $port");
if (!empty($allowed_ips)) {
    mllp_log("Allowed IPs: " . implode(', ', $allowed_ips));
} else {
    mllp_log("Allowed IPs: ALL (no restriction)");
}

EventAuditLogger::instance()->newEvent(
    "mllp_listener",
    "system",
    "",
    1,
    "MLLP listener started on port $port"
);

// ── Error Handler (prevent infinite recursion from xlt/HelpfulDie) ─────────
// Only active during message dispatch — not during the accept loop.
// The accept loop uses @stream_socket_accept which triggers harmless timeouts.

$mllp_processing_message = false;

set_error_handler(function ($errno, $errstr, $errfile, $errline) use (&$mllp_processing_message) {
    // Only convert errors to exceptions during message processing
    if ($mllp_processing_message) {
        throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
    }
    // Outside message processing, use default PHP error handling
    return false;
}, E_ALL);

register_shutdown_function(function () use ($server) {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR])) {
        mllp_log("FATAL ERROR: {$error['message']} in {$error['file']}:{$error['line']}");
    }
});

// ── Main Accept Loop ───────────────────────────────────────────────────────

while ($running) {
    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }

    $client = @stream_socket_accept($server, 1);
    if (!$client) {
        continue;
    }

    $peer = stream_socket_get_name($client, true);
    $peer_ip = explode(':', $peer)[0] ?? '';

    // IP whitelist check
    if (!empty($allowed_ips) && !in_array($peer_ip, $allowed_ips)) {
        mllp_log("REJECTED connection from $peer (not in allowed IPs)");
        fclose($client);
        continue;
    }

    mllp_log("Connection from $peer");
    stream_set_timeout($client, 30);

    // Read MLLP-framed message
    $hl7 = mllp_read_message($client);
    if ($hl7 === false) {
        mllp_log("  Failed to read MLLP message from $peer");
        fclose($client);
        continue;
    }

    mllp_log("  Received " . strlen($hl7) . " bytes");

    // Parse message type from MSH-9
    $msg_type = mllp_get_message_type($hl7);
    mllp_log("  Message type: $msg_type");

    // Reconnect DB before each message (long-running process, connections go stale)
    mllp_ensure_db();

    // Enable error-to-exception conversion during message processing
    $mllp_processing_message = true;

    // Dispatch to handler (wrapped in try-catch so one bad message can't kill the listener)
    try {
        $result = mllp_dispatch($hl7, $msg_type);
    } catch (\Throwable $e) {
        mllp_log("  CAUGHT EXCEPTION: " . $e->getMessage());
        mllp_log("  File: " . $e->getFile() . ":" . $e->getLine());
        $result = [
            'error' => "Exception: " . $e->getMessage(),
            'detail' => "$msg_type processing threw an exception"
        ];
    }

    // Disable error-to-exception conversion outside message processing
    $mllp_processing_message = false;

    // Build and send ACK
    if (empty($result['error'])) {
        $ack = build_hl7_ack($hl7, 'AA');
        mllp_log("  Result: OK - ACK AA sent");
    } else {
        $ack = build_hl7_ack($hl7, 'AE', $result['error']);
        mllp_log("  Result: ERROR - " . $result['error']);
    }

    // Send MLLP-framed ACK
    $ack_framed = "\x0b" . $ack . "\x1c\x0d";
    @fwrite($client, $ack_framed);
    @fflush($client);
    // Allow the remote side (e.g. OIE) to read the ACK before closing
    usleep(100000); // 100ms
    fclose($client);

    // Audit log
    EventAuditLogger::instance()->newEvent(
        "mllp_receive",
        "system",
        "",
        empty($result['error']) ? 1 : 0,
        "MLLP $msg_type from $peer" .
            (empty($result['error']) ? " - OK" : " - ERROR: " . $result['error']) .
            (!empty($result['detail']) ? " | " . $result['detail'] : "")
    );
}

// ── Shutdown ───────────────────────────────────────────────────────────────

fclose($server);
mllp_log("=== MLLP Listener Stopped ===");

EventAuditLogger::instance()->newEvent(
    "mllp_listener",
    "system",
    "",
    1,
    "MLLP listener stopped"
);

// ── Helper Functions ───────────────────────────────────────────────────────

/**
 * Read an MLLP-framed message from a socket.
 *
 * MLLP frame: VT (0x0B) + HL7 message + FS (0x1C) + CR (0x0D)
 *
 * @param  resource $socket
 * @return string|false  HL7 message content (without framing), or false on error.
 */
function mllp_read_message($socket)
{
    $buffer = '';
    $timeout = 30;
    $start = time();

    while (true) {
        $chunk = @fread($socket, 8192);
        if ($chunk === false || $chunk === '') {
            if (feof($socket)) {
                break;
            }
            $meta = stream_get_meta_data($socket);
            if ($meta['timed_out'] || (time() - $start) > $timeout) {
                return false;
            }
            usleep(10000); // 10ms
            continue;
        }
        $buffer .= $chunk;

        // Check for MLLP end-of-message marker (FS + CR)
        if (strpos($buffer, "\x1c\x0d") !== false) {
            break;
        }

        if ((time() - $start) > $timeout) {
            return false;
        }
    }

    if (empty($buffer)) {
        return false;
    }

    // Strip MLLP framing
    $msg = $buffer;
    // Remove leading VT (0x0B)
    if (isset($msg[0]) && $msg[0] === "\x0b") {
        $msg = substr($msg, 1);
    }
    // Remove trailing FS+CR (0x1C 0x0D)
    $end_pos = strpos($msg, "\x1c\x0d");
    if ($end_pos !== false) {
        $msg = substr($msg, 0, $end_pos);
    }
    // Also handle just FS without CR
    $msg = rtrim($msg, "\x1c\x0d");

    // Normalize line endings to \r (HL7 standard)
    $msg = str_replace(["\r\n", "\n"], "\r", $msg);

    return $msg;
}

/**
 * Extract MSH-9 message type from HL7 message.
 *
 * @param  string $hl7
 * @return string  e.g., "ORU^R01", "ADT^A04", "SIU^S12"
 */
function mllp_get_message_type($hl7)
{
    $d1 = substr($hl7, 3, 1); // field delimiter
    $segs = explode("\r", $hl7);
    if (empty($segs[0])) {
        return 'UNKNOWN';
    }
    $msh = explode($d1, $segs[0]);
    return $msh[8] ?? 'UNKNOWN';
}

/**
 * Dispatch HL7 message to the appropriate handler based on message type.
 *
 * @param  string $hl7       Raw HL7 message
 * @param  string $msg_type  MSH-9 value (e.g., "ORU^R01")
 * @return array  ['error' => string|null, 'detail' => string]
 */
function mllp_dispatch($hl7, $msg_type)
{
    $detail = '';

    // ORU^R01 with embedded PDF → auto-transform to MDM^T02 for document storage.
    // eCW sends locked Progress Notes as ORU^R01 with Base64 PDF in OBX.5 (ED type).
    // OpenEMR's receive_hl7_results() only stores documents via the MDM path,
    // so we transform ORU→MDM inline before processing.
    if (stripos($msg_type, 'ORU') !== false && mllp_oru_has_embedded_document($hl7)) {
        mllp_log("  ORU with embedded document detected — transforming to MDM^T02");
        $hl7 = mllp_transform_oru_to_mdm($hl7);
        $msg_type = 'MDM^T02';
        mllp_log("  Transformed message type: $msg_type");
    }

    // ORU (Lab Results / Progress Notes) or MDM (Medical Documents)
    if (stripos($msg_type, 'ORU') !== false || stripos($msg_type, 'MDM') !== false) {
        $matchreq = '';
        $lab_id = mllp_resolve_lab_id($hl7);
        // If the sending lab is known and the message has a placer order number
        // (our procedure_order_id), use bidirectional mode for direct order matching.
        $direction = ($lab_id > 0 && mllp_has_placer_order($hl7)) ? 'B' : 'R';
        mllp_log("  Lab ID: $lab_id, Direction: $direction");
        $result = receive_hl7_results($hl7, $matchreq, $lab_id, $direction, false);

        if (!empty($result['fatal'])) {
            return [
                'error' => "HL7 parse error: " . implode('; ', $result['mssgs'] ?? ['Unknown error']),
                'detail' => "$msg_type processing failed"
            ];
        }

        $msgs = $result['mssgs'] ?? [];
        $detail = "$msg_type processed" . (!empty($msgs) ? ": " . implode('; ', $msgs) : '');

        // If patient matching is needed, log it but don't fail
        if (!empty($result['needmatch'])) {
            $detail .= " (patient matching required - check pending matches)";
        }

        return ['error' => null, 'detail' => $detail];
    }

    // ADT (Patient Registration / Demographics Update)
    if (stripos($msg_type, 'ADT') !== false) {
        $err = receive_hl7_adt($hl7);
        if (!empty($err)) {
            return ['error' => $err, 'detail' => "$msg_type processing failed"];
        }
        return ['error' => null, 'detail' => "$msg_type patient processed"];
    }

    // SIU (Appointment Scheduling)
    if (stripos($msg_type, 'SIU') !== false) {
        $err = receive_hl7_siu($hl7);
        if (!empty($err)) {
            return ['error' => $err, 'detail' => "$msg_type processing failed"];
        }
        return ['error' => null, 'detail' => "$msg_type appointment processed"];
    }

    // DFT (Billing / Charges)
    if (stripos($msg_type, 'DFT') !== false) {
        $err = receive_hl7_dft($hl7);
        if (!empty($err)) {
            return ['error' => $err, 'detail' => "$msg_type processing failed"];
        }
        return ['error' => null, 'detail' => "$msg_type billing processed"];
    }

    return [
        'error' => "Unsupported message type: $msg_type",
        'detail' => "No handler for $msg_type"
    ];
}

/**
 * Build an HL7 ACK message in response to a received message.
 *
 * @param  string $hl7        Original HL7 message
 * @param  string $ack_code   AA (accepted), AE (error), AR (rejected)
 * @param  string $error_msg  Error text (for AE/AR)
 * @return string             Complete HL7 ACK message
 */
function build_hl7_ack($hl7, $ack_code = 'AA', $error_msg = '')
{
    $d1 = substr($hl7, 3, 1); // field delimiter (|)
    $segs = explode("\r", $hl7);
    $msh = explode($d1, $segs[0]);

    // Extract original MSH fields
    $send_app = $msh[2] ?? '';
    $send_fac = $msh[3] ?? '';
    $recv_app = $msh[4] ?? '';
    $recv_fac = $msh[5] ?? '';
    $msg_ctrl_id = $msh[9] ?? '';
    $proc_id = $msh[10] ?? 'P';
    $version = $msh[11] ?? '2.3';

    $timestamp = date('YmdHis');
    $ack_ctrl_id = 'ACK' . $timestamp;

    // MSH: swap sender/receiver
    $ack_msh = "MSH|^~\\&|$recv_app|$recv_fac|$send_app|$send_fac|$timestamp||ACK|$ack_ctrl_id|$proc_id|$version";

    // MSA: acknowledgment code + original message control ID
    $ack_msa = "MSA|$ack_code|$msg_ctrl_id";
    if (!empty($error_msg)) {
        $ack_msa .= "|" . str_replace(["\r", "\n", "|"], [' ', ' ', '\\F\\'], $error_msg);
    }

    return $ack_msh . "\r" . $ack_msa;
}

/**
 * Ensure DB connection is alive before processing a message.
 * Long-running daemons lose their MySQL connection after wait_timeout (default 8h).
 * This pings the connection and reconnects if stale.
 */
function mllp_ensure_db()
{
    try {
        $db = $GLOBALS['adodb']['db'] ?? null;
        if ($db && method_exists($db, 'Execute')) {
            $result = @$db->Execute("SELECT 1");
            if ($result !== false) {
                return; // connection is alive
            }
        }
    } catch (\Throwable $e) {
        // connection is dead, fall through to reconnect
    }

    // Force reconnect by re-including the DB setup
    mllp_log("  DB connection stale, reconnecting...");
    try {
        if (isset($GLOBALS['adodb']['db'])) {
            @$GLOBALS['adodb']['db']->Close();
        }
        require($GLOBALS['srcdir'] . '/sql_connect.php');
        mllp_log("  DB reconnected successfully");
    } catch (\Throwable $e) {
        mllp_log("  DB reconnect FAILED: " . $e->getMessage());
    }
}

/**
 * Log a message to stdout with timestamp.
 */
function mllp_log($message)
{
    $ts = date('Y-m-d H:i:s');
    echo "[$ts] $message\n";
}

/**
 * Resolve a lab_id (procedure_providers.ppid) from the MSH-4 Sending Facility field.
 *
 * If MSH-4 matches a procedure_providers.name, return that provider's ppid.
 * Otherwise return 0 (unknown sender — existing behavior).
 *
 * @param  string $hl7  Raw HL7 message
 * @return int          procedure_providers.ppid, or 0 if not found
 */
function mllp_resolve_lab_id($hl7)
{
    $d1 = substr($hl7, 3, 1);
    $segs = explode("\r", $hl7);
    $msh = explode($d1, $segs[0]);
    $sending_facility = trim($msh[3] ?? '');

    if ($sending_facility === '') {
        return 0;
    }

    $row = sqlQuery(
        "SELECT ppid FROM procedure_providers WHERE name = ? LIMIT 1",
        array($sending_facility)
    );

    return !empty($row['ppid']) ? intval($row['ppid']) : 0;
}

/**
 * Check if the first OBR segment contains a valid placer order number in OBR-2.
 *
 * A non-zero integer in OBR-2 indicates the sending system used the OpenEMR
 * procedure_order_id as the placer order number, enabling bidirectional matching.
 *
 * @param  string $hl7  Raw HL7 message
 * @return bool
 */
function mllp_has_placer_order($hl7)
{
    $d1 = substr($hl7, 3, 1);
    $segs = explode("\r", $hl7);
    foreach ($segs as $seg) {
        $fields = explode($d1, $seg);
        if (($fields[0] ?? '') === 'OBR') {
            $placer = intval($fields[2] ?? 0);
            return $placer > 0;
        }
    }
    return false;
}

/**
 * Check if an ORU^R01 message contains an embedded document (ED-type OBX).
 *
 * eCW sends Progress Notes as ORU^R01 with the PDF Base64-encoded in OBX.5
 * using the ED (Encapsulated Data) value type. This detects that pattern
 * so we can auto-transform to MDM^T02 for document storage.
 *
 * @param  string $hl7  Raw HL7 message
 * @return bool
 */
function mllp_oru_has_embedded_document($hl7)
{
    $segs = explode("\r", $hl7);
    $d1 = substr($hl7, 3, 1); // field delimiter (|)

    foreach ($segs as $seg) {
        $fields = explode($d1, $seg);
        // OBX segment with value type ED (Encapsulated Data)
        if (($fields[0] ?? '') === 'OBX' && strtoupper($fields[2] ?? '') === 'ED') {
            return true;
        }
    }
    return false;
}

/**
 * Transform an ORU^R01 with embedded document into MDM^T02.
 *
 * Performs the same transformation as the OIE CH-N channel:
 *   - MSH-9: ORU^R01 → MDM^T02
 *   - PID.3: set from PID.4 (eCW Account Number) > PID.3 (MRN) > PID.2 (Internal ID)
 *   - ORC: removed
 *   - OBR: replaced with TXA segment (Progress Notes category)
 *   - OBX: passed through (Base64 PDF)
 *   - PV1: passed through
 *
 * @param  string $hl7  Raw ORU^R01 HL7 message
 * @return string       Transformed MDM^T02 HL7 message
 */
function mllp_transform_oru_to_mdm($hl7)
{
    $d1 = substr($hl7, 3, 1); // field delimiter (|)
    $segs = explode("\r", $hl7);
    $out = [];
    $obs_datetime = '';
    $filler_order = '';

    foreach ($segs as $seg) {
        if (empty(trim($seg))) {
            continue;
        }
        $fields = explode($d1, $seg);
        $seg_type = $fields[0] ?? '';

        if ($seg_type === 'MSH') {
            // Rewrite MSH-9 from ORU^R01 to MDM^T02
            $fields[8] = 'MDM^T02';
            $out[] = implode($d1, $fields);
        } elseif ($seg_type === 'PID') {
            // eCW spec: PID-2 = Internal ID, PID-3 = MRN, PID-4 = eCW Account Number
            // Map preferred ID → PID.3 (pubpid for patient matching)
            $pid2 = explode('^', $fields[2] ?? '')[0];  // PID.2 Internal ID
            $pid3 = explode('^', $fields[3] ?? '')[0];  // PID.3 MRN
            $pid4 = explode('^', $fields[4] ?? '')[0];  // PID.4 eCW Account Number
            $pubpid = $pid4 ?: $pid3 ?: $pid2;           // Account Number preferred
            if (!empty($pubpid)) {
                $fields[3] = $pubpid;
            }
            $out[] = implode($d1, $fields);
        } elseif ($seg_type === 'PV1') {
            $out[] = $seg;
        } elseif ($seg_type === 'ORC') {
            // Skip ORC — not used in MDM
        } elseif ($seg_type === 'OBR') {
            // Extract fields for TXA, then replace OBR with TXA
            $filler_order = $fields[3] ?? '';
            $obs_datetime = $fields[7] ?? date('YmdHis');
            $unique_id = $filler_order ?: ('PN-' . time());
            // TXA: 1=SetID, 2=DocType, 3=empty, 4=ActivityDateTime, ..., 13=UniqueDocID, ..., 17=CompletionStatus
            $txa = "TXA{$d1}1{$d1}Progress Notes{$d1}{$d1}{$obs_datetime}"
                 . str_repeat($d1, 8)
                 . "{$d1}{$unique_id}"
                 . str_repeat($d1, 3)
                 . "{$d1}AU";
            $out[] = $txa;
        } elseif ($seg_type === 'OBX') {
            $out[] = $seg;
        }
        // Other segments are skipped
    }

    return implode("\r", $out) . "\r";
}
