<?php

/**
 * Progress Note Push Listener - Sends ORU^R01 with embedded PDF on clinical note save.
 *
 * Called directly from interface/forms/clinical_notes/save.php after records are saved.
 * Follows the same guard-check pattern as mdm_push_listener.php for MDM documents.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\SystemLogger;

/**
 * Push progress notes as ORU^R01 with embedded PDF to the configured endpoint.
 *
 * @param int   $pid       Patient ID.
 * @param int   $encounter Encounter ID.
 * @param array $notes     Array of clinical note records (optional, loaded from DB if empty).
 */
function pn_push_send($pid, $encounter, $notes = array())
{
    // Guard: Is PN push enabled?
    if (empty($GLOBALS['pn_push_enabled'])) {
        return;
    }

    // Guard: Is a provider configured?
    $ppid = (int)($GLOBALS['pn_push_provider_id'] ?? 0);
    if ($ppid <= 0) {
        return;
    }

    // Guard: Valid patient and encounter
    if (empty($pid) || empty($encounter)) {
        return;
    }

    // Guard: Prevent re-push of notes that arrived via inbound ORU
    if (!empty($GLOBALS['_pn_receiving_in_progress'])) {
        return;
    }

    $logger = new SystemLogger();

    try {
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        require_once(__DIR__ . "/../interface/orders/gen_hl7_oru_pn.inc.php");

        $hl7_out = '';
        $err = gen_hl7_oru_pn($pid, $encounter, $ppid, $hl7_out, $notes);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "PN push: HL7 generation failed - " . $err,
                ['error' => $err, 'pid' => $pid, 'encounter' => $encounter]
            );
            return;
        }

        // Send via MLLP/WHTTP (uses send_hl7_order from gen_hl7_order.inc.php)
        $err = send_hl7_order($ppid, $hl7_out);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "PN push: transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'pid' => $pid, 'encounter' => $encounter]
            );
            return;
        }

        // Audit log
        EventAuditLogger::instance()->newEvent(
            "pn_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "ORU^R01 sent - Patient: $pid, Encounter: $encounter, Provider: $ppid"
        );

        $logger->debug(
            "PN push: successfully sent ORU^R01",
            ['pid' => $pid, 'encounter' => $encounter, 'ppid' => $ppid]
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "PN push: unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'pid' => $pid, 'encounter' => $encounter]
        );
    }
}
