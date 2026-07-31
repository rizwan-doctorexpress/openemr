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
use OpenEMR\Events\Services\ServiceSaveEvent;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\SystemLogger;

/**
 * Listener callback for patient creation events.
 *
 * Defers the ADT^A04 to the end of the PHP request (via register_shutdown_function)
 * so that insurance data saved AFTER the patient record — but in the same request —
 * is included in the message.  Example: new_comprehensive_save.php saves demographics
 * first (which fires PatientCreatedEvent), then saves insurance via newInsuranceData().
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

    // Defer A04 to end of request so insurance/employer/history data saved
    // later in the same request is included in the message.
    $GLOBALS['_adt_deferred_a04'] = [
        'pid'  => $patientData['pid'],
        'ppid' => $ppid,
    ];

    static $shutdownRegistered = false;
    if (!$shutdownRegistered) {
        register_shutdown_function('adt_push_send_deferred_a04');
        $shutdownRegistered = true;
    }
}

/**
 * Shutdown callback — sends the deferred ADT^A04 after all saves in the
 * current request have completed (demographics + insurance + employer).
 */
function adt_push_send_deferred_a04(): void
{
    $deferred = $GLOBALS['_adt_deferred_a04'] ?? null;
    if (empty($deferred)) {
        return;
    }

    // Clear so it won't fire twice
    unset($GLOBALS['_adt_deferred_a04']);

    $pid  = (int)$deferred['pid'];
    $ppid = (int)$deferred['ppid'];
    if ($pid <= 0 || $ppid <= 0) {
        return;
    }

    $logger = new SystemLogger();

    try {
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        require_once(__DIR__ . "/../interface/orders/gen_hl7_adt.inc.php");
        require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

        $hl7_out = '';
        $err = gen_hl7_adt($pid, $ppid, 'A04', $hl7_out);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "ADT push: HL7 generation failed - " . $err,
                ['error' => $err, 'pid' => $pid]
            );
            return;
        }

        $err = send_hl7_order($ppid, $hl7_out, 'adt_patient_push');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "ADT push: transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'pid' => $pid]
            );
            return;
        }

        EventAuditLogger::instance()->newEvent(
            "adt_patient_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "ADT^A04 sent - Patient PID: " . $pid .
            ", Provider: $ppid"
        );

        $logger->debug(
            "ADT push: successfully sent ADT^A04",
            ['pid' => $pid, 'ppid' => $ppid]
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "ADT push: unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'pid' => $pid]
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

/**
 * Listener callback for insurance data save events.
 * Generates and sends ADT^A08 (Update) when insurance data is saved via InsuranceService,
 * so that eCW receives the IN1 segments with the patient's insurance information.
 *
 * @param ServiceSaveEvent $event The service save event.
 */
function adt_push_on_insurance_saved(ServiceSaveEvent $event): void
{
    // Guard: Is ADT push enabled?
    if (empty($GLOBALS['adt_push_enabled'])) {
        return;
    }

    // Guard: Prevent re-push of insurance that arrived via incoming HL7
    if (!empty($GLOBALS['_adt_receiving_in_progress'])) {
        return;
    }

    // Guard: If a deferred A04 is pending for this patient (same request),
    // skip the A08 — the A04 will include the insurance data.
    if (!empty($GLOBALS['_adt_deferred_a04'])) {
        return;
    }

    // Guard: Only act on InsuranceService saves (not other services using ServiceSaveEvent)
    $service = $event->getService();
    if (!($service instanceof \OpenEMR\Services\InsuranceService)) {
        return;
    }

    // Guard: Is a provider configured?
    $ppid = (int)($GLOBALS['adt_push_provider_id'] ?? 0);
    if ($ppid <= 0) {
        return;
    }

    // Guard: Must have a valid pid
    $saveData = $event->getSaveData();
    $pid = (int)($saveData['pid'] ?? 0);
    if ($pid <= 0) {
        return;
    }

    // Guard: Only send A08 if eCW has confirmed this patient (pubpid set by reflex)
    $pdrow = sqlQuery("SELECT pubpid FROM patient_data WHERE pid = ?", [$pid]);
    $pubpid = trim($pdrow['pubpid'] ?? '');
    if (empty($pubpid) || $pubpid === (string)$pid) {
        return;
    }

    // Guard: Must have a valid insurance provider (company ID) — skip empty/self-pay-without-company
    if (empty($saveData['provider'])) {
        return;
    }

    $logger = new SystemLogger();

    try {
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        require_once(__DIR__ . "/../interface/orders/gen_hl7_adt.inc.php");
        require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

        $hl7_out = '';
        $err = gen_hl7_adt($pid, $ppid, 'A08', $hl7_out);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "ADT push (insurance save): HL7 generation failed - " . $err,
                ['error' => $err, 'pid' => $pid]
            );
            return;
        }

        $err = send_hl7_order($ppid, $hl7_out, 'adt_patient_push');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "ADT push (insurance save): transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'pid' => $pid]
            );
            return;
        }

        EventAuditLogger::instance()->newEvent(
            "adt_patient_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "ADT^A08 sent (insurance update) - Patient PID: " . $pid .
            ", Provider: $ppid, Insurance type: " . ($saveData['type'] ?? 'unknown')
        );

        $logger->debug(
            "ADT push: successfully sent ADT^A08 after insurance save",
            ['pid' => $pid, 'ppid' => $ppid, 'insurance_type' => $saveData['type'] ?? '']
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "ADT push (insurance save): unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'pid' => $pid]
        );
    }
}
