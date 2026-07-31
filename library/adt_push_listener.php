<?php

/**
 * ADT Push Listener - Handles pushing ADT^A04/A08 HL7 messages.
 *
 * Registers listeners for PatientCreatedEvent and PatientUpdatedEvent. When a patient
 * is created or updated, it generates and sends the appropriate ADT HL7 message via
 * MLLP or WHTTP to the configured procedure provider endpoint.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Events\Patient\PatientCreatedEvent;
use OpenEMR\Events\Patient\PatientUpdatedEvent;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\SystemLogger;

/**
 * Listener callback for patient creation events.
 * Generates and sends ADT^A04 (Register) if conditions are met.
 *
 * @param PatientCreatedEvent $event The patient creation event.
 */
function adt_push_on_patient_created(PatientCreatedEvent $event): void
{
    // Guard: Is ADT push enabled?
    if (empty($GLOBALS['adt_push_enabled'])) {
        return;
    }

    // Guard: Prevent re-push of patients that arrived via incoming ADT
    if (!empty($GLOBALS['_adt_receiving_in_progress'])) {
        return;
    }

    // Guard: Is a provider configured?
    $ppid = (int)($GLOBALS['adt_push_provider_id'] ?? 0);
    if ($ppid <= 0) {
        return;
    }

    // Guard: Patient must have a valid pid
    $patientData = $event->getPatientData();
    if (empty($patientData['pid'])) {
        return;
    }

    $logger = new SystemLogger();

    try {
        // Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        // Generate the ADT^A04 message
        require_once(__DIR__ . "/../interface/orders/gen_hl7_adt.inc.php");
        require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

        $hl7_out = '';
        $err = gen_hl7_adt($patientData['pid'], $ppid, 'A04', $hl7_out);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "ADT push: HL7 generation failed - " . $err,
                ['error' => $err, 'pid' => $patientData['pid']]
            );
            return;
        }

        // Send via the existing send mechanism (MLLP, WHTTP, etc.)
        $err = send_hl7_order($ppid, $hl7_out, 'adt_patient_push');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "ADT push: transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'pid' => $patientData['pid']]
            );
            return;
        }

        // Log success
        EventAuditLogger::instance()->newEvent(
            "adt_patient_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "ADT^A04 sent - Patient PID: " . $patientData['pid'] .
            ", Provider: $ppid"
        );

        $logger->debug(
            "ADT push: successfully sent ADT^A04",
            [
                'pid' => $patientData['pid'],
                'ppid' => $ppid
            ]
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "ADT push: unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'pid' => $patientData['pid']]
        );
    }
}

/**
 * Listener callback for patient update events.
 * Generates and sends ADT^A08 (Update) if conditions are met.
 *
 * @param PatientUpdatedEvent $event The patient update event.
 */
function adt_push_on_patient_updated(PatientUpdatedEvent $event): void
{
    // Guard: Is ADT push enabled?
    if (empty($GLOBALS['adt_push_enabled'])) {
        return;
    }

    // Guard: Prevent re-push of patients that arrived via incoming ADT
    if (!empty($GLOBALS['_adt_receiving_in_progress'])) {
        return;
    }

    // Guard: Is a provider configured?
    $ppid = (int)($GLOBALS['adt_push_provider_id'] ?? 0);
    if ($ppid <= 0) {
        return;
    }

    // Guard: Patient must have a valid pid
    // Note: getNewPatientData() may return a flat array (from databaseUpdate)
    // or a ProcessingResult-style array [0 => [...]] (from update-by-UUID).
    $newData = $event->getNewPatientData();
    if (isset($newData[0]) && is_array($newData[0])) {
        $newData = $newData[0];
    }
    $pid = $newData['pid'] ?? 0;
    if (empty($pid)) {
        return;
    }

    $logger = new SystemLogger();

    // Guard: Only send A08 if eCW has confirmed this patient with their account number.
    // If pubpid is empty or equals pid (fallback), the reflex ADT from eCW hasn't arrived
    // yet. Sending A08 with an unconfirmed PID-2 causes eCW to create a duplicate patient
    // instead of updating the existing one.
    $pdrow = sqlQuery("SELECT pubpid FROM patient_data WHERE pid = ?", [$pid]);
    $pubpid = trim($pdrow['pubpid'] ?? '');
    if (empty($pubpid) || $pubpid === (string)$pid) {
        $logger->debug(
            "ADT push: skipping A08 — eCW account number not yet confirmed (pubpid not set by reflex)",
            ['pid' => $pid, 'pubpid' => $pubpid]
        );
        return;
    }

    try {
        // Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        // Generate the ADT^A08 message
        require_once(__DIR__ . "/../interface/orders/gen_hl7_adt.inc.php");
        require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

        $hl7_out = '';
        $err = gen_hl7_adt($pid, $ppid, 'A08', $hl7_out);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "ADT push: HL7 generation failed - " . $err,
                ['error' => $err, 'pid' => $pid]
            );
            return;
        }

        // Send via the existing send mechanism (MLLP, WHTTP, etc.)
        $err = send_hl7_order($ppid, $hl7_out, 'adt_patient_push');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "ADT push: transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'pid' => $pid]
            );
            return;
        }

        // Log success
        EventAuditLogger::instance()->newEvent(
            "adt_patient_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "ADT^A08 sent - Patient PID: " . $pid .
            ", Provider: $ppid"
        );

        $logger->debug(
            "ADT push: successfully sent ADT^A08",
            [
                'pid' => $pid,
                'ppid' => $ppid
            ]
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "ADT push: unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'pid' => $pid]
        );
    }
}
