<?php

/**
 * SIU Push Listener - Handles pushing SIU^S12/S13/S15 HL7 messages.
 *
 * Registers listeners for AppointmentCreatedEvent, AppointmentUpdatedEvent, and
 * AppointmentDeletedEvent. When an appointment is created, updated, or deleted,
 * it generates and sends the appropriate SIU HL7 message via MLLP or WHTTP to
 * the configured procedure provider endpoint.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Events\Appointments\AppointmentCreatedEvent;
use OpenEMR\Events\Appointments\AppointmentUpdatedEvent;
use OpenEMR\Events\Appointments\AppointmentDeletedEvent;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\SystemLogger;

/**
 * Listener callback for appointment creation events.
 * Generates and sends SIU^S12 (New Appointment) if conditions are met.
 *
 * @param AppointmentCreatedEvent $event The appointment creation event.
 */
function siu_push_on_appointment_created(AppointmentCreatedEvent $event): void
{
    // Guard: Is SIU push enabled?
    if (empty($GLOBALS['siu_push_enabled'])) {
        return;
    }

    // Guard: Prevent re-push of appointments that arrived via incoming SIU
    if (!empty($GLOBALS['_siu_receiving_in_progress'])) {
        return;
    }

    // Guard: Is a provider configured?
    $ppid = (int)($GLOBALS['siu_push_provider_id'] ?? 0);
    if ($ppid <= 0) {
        return;
    }

    // Guard: Must have a valid appointment eid
    if ($event->getEid() <= 0) {
        return;
    }

    $logger = new SystemLogger();

    try {
        // Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        // Generate the SIU^S12 message
        require_once(__DIR__ . "/../interface/orders/gen_hl7_siu.inc.php");
        require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

        $hl7_out = '';
        $err = gen_hl7_siu($event->getEid(), $ppid, 'S12', $hl7_out);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "SIU push: HL7 generation failed - " . $err,
                ['error' => $err, 'eid' => $event->getEid()]
            );
            return;
        }

        // Send via the existing send mechanism (MLLP, WHTTP, etc.)
        $err = send_hl7_order($ppid, $hl7_out, 'siu_appt_push');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "SIU push: transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'eid' => $event->getEid()]
            );
            return;
        }

        // Log success
        EventAuditLogger::instance()->newEvent(
            "siu_appt_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "SIU^S12 sent - Appointment EID: " . $event->getEid() .
            ", Patient: " . $event->getPid() .
            ", Provider: $ppid"
        );

        $logger->debug(
            "SIU push: successfully sent SIU^S12",
            [
                'eid' => $event->getEid(),
                'pid' => $event->getPid(),
                'ppid' => $ppid
            ]
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "SIU push: unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'eid' => $event->getEid()]
        );
    }
}

/**
 * Listener callback for appointment update events.
 * Generates and sends SIU^S13 (Rescheduled Appointment) if conditions are met.
 *
 * @param AppointmentUpdatedEvent $event The appointment update event.
 */
function siu_push_on_appointment_updated(AppointmentUpdatedEvent $event): void
{
    // Guard: Is SIU push enabled?
    if (empty($GLOBALS['siu_push_enabled'])) {
        return;
    }

    // Guard: Prevent re-push of appointments that arrived via incoming SIU
    if (!empty($GLOBALS['_siu_receiving_in_progress'])) {
        return;
    }

    // Guard: Is a provider configured?
    $ppid = (int)($GLOBALS['siu_push_provider_id'] ?? 0);
    if ($ppid <= 0) {
        return;
    }

    // Guard: Must have a valid appointment eid
    if ($event->getEid() <= 0) {
        return;
    }

    $logger = new SystemLogger();

    try {
        // Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        // Generate the SIU^S14 message (eCW uses S14 for modification, not S13)
        require_once(__DIR__ . "/../interface/orders/gen_hl7_siu.inc.php");
        require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

        $hl7_out = '';
        $err = gen_hl7_siu($event->getEid(), $ppid, 'S14', $hl7_out);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "SIU push: HL7 generation failed - " . $err,
                ['error' => $err, 'eid' => $event->getEid()]
            );
            return;
        }

        // Send via the existing send mechanism (MLLP, WHTTP, etc.)
        $err = send_hl7_order($ppid, $hl7_out, 'siu_appt_push');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "SIU push: transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'eid' => $event->getEid()]
            );
            return;
        }

        // Log success
        EventAuditLogger::instance()->newEvent(
            "siu_appt_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "SIU^S14 sent - Appointment EID: " . $event->getEid() .
            ", Provider: $ppid"
        );

        $logger->debug(
            "SIU push: successfully sent SIU^S14",
            [
                'eid' => $event->getEid(),
                'ppid' => $ppid
            ]
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "SIU push: unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'eid' => $event->getEid()]
        );
    }
}

/**
 * Listener callback for appointment deletion events.
 * Generates and sends SIU^S15 (Cancelled Appointment) if conditions are met.
 *
 * Uses pre-deletion appointment data from the event since the record no longer
 * exists in the database at this point.
 *
 * @param AppointmentDeletedEvent $event The appointment deletion event.
 */
function siu_push_on_appointment_deleted(AppointmentDeletedEvent $event): void
{
    // Guard: Is SIU push enabled?
    if (empty($GLOBALS['siu_push_enabled'])) {
        return;
    }

    // Guard: Prevent re-push of appointments that arrived via incoming SIU
    if (!empty($GLOBALS['_siu_receiving_in_progress'])) {
        return;
    }

    // Guard: Is a provider configured?
    $ppid = (int)($GLOBALS['siu_push_provider_id'] ?? 0);
    if ($ppid <= 0) {
        return;
    }

    // Guard: Must have a valid appointment eid
    if ($event->getEid() <= 0) {
        return;
    }

    $logger = new SystemLogger();

    try {
        // Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        // Generate the SIU^S15 message from pre-deletion data
        require_once(__DIR__ . "/../interface/orders/gen_hl7_siu.inc.php");
        require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

        $hl7_out = '';
        $appointmentData = $event->getAppointmentData();

        // Map getAppointment() field aliases to names expected by gen_hl7_siu_from_data()
        $fieldMap = [
            'patient_street'      => 'street',
            'patient_city'        => 'city',
            'patient_state'       => 'state',
            'patient_postal_code' => 'postal_code',
            'pce_aid_npi'         => 'provider_npi',
        ];
        foreach ($fieldMap as $src => $dest) {
            if (isset($appointmentData[$src]) && !isset($appointmentData[$dest])) {
                $appointmentData[$dest] = $appointmentData[$src];
            }
        }

        $err = gen_hl7_siu_from_data($appointmentData, $ppid, 'S22', $hl7_out);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "SIU push: HL7 generation failed - " . $err,
                ['error' => $err, 'eid' => $event->getEid()]
            );
            return;
        }

        // Send via the existing send mechanism (MLLP, WHTTP, etc.)
        $err = send_hl7_order($ppid, $hl7_out, 'siu_appt_push');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "SIU push: transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'eid' => $event->getEid()]
            );
            return;
        }

        // Log success
        $pid = $appointmentData['pc_pid'] ?? $appointmentData['pid'] ?? '';
        EventAuditLogger::instance()->newEvent(
            "siu_appt_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "SIU^S15 sent - Appointment EID: " . $event->getEid() .
            ", Patient: " . $pid .
            ", Provider: $ppid"
        );

        $logger->debug(
            "SIU push: successfully sent SIU^S15",
            [
                'eid' => $event->getEid(),
                'pid' => $pid,
                'ppid' => $ppid
            ]
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "SIU push: unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'eid' => $event->getEid()]
        );
    }
}
