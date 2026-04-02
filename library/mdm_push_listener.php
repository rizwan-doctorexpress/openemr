<?php

/**
 * MDM Push Listener - Handles pushing documents as MDM HL7 messages.
 *
 * Registers listeners for PatientDocumentCreateEvent (MDM^T02) and
 * PatientDocumentReplaceEvent (MDM^T10). When a document is created or replaced
 * in a qualifying category, it generates and sends the appropriate MDM message via
 * MLLP or WHTTP to the configured procedure provider endpoint.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Events\PatientDocuments\PatientDocumentCreateEvent;
use OpenEMR\Events\PatientDocuments\PatientDocumentReplaceEvent;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\SystemLogger;

/**
 * Listener callback for document creation events.
 * Generates and sends MDM^T02 if conditions are met.
 *
 * @param PatientDocumentCreateEvent $event The document creation event.
 */
function mdm_push_on_document_create(PatientDocumentCreateEvent $event): void
{
    // Guard: Is MDM push enabled?
    if (empty($GLOBALS['mdm_push_enabled'])) {
        return;
    }

    // Guard: Is a provider configured?
    $ppid = (int)($GLOBALS['mdm_push_provider_id'] ?? 0);
    if ($ppid <= 0) {
        return;
    }

    // Guard: Check category filter (if set)
    $allowed_categories = trim($GLOBALS['mdm_push_category_ids'] ?? '');
    if (!empty($allowed_categories)) {
        $cat_list = array_map('intval', explode(',', $allowed_categories));
        if (!in_array($event->getCategoryId(), $cat_list)) {
            return; // This category is not configured for MDM push
        }
    }

    // Guard: Skip non-patient documents
    if ($event->getPatientId() <= 0) {
        return;
    }

    // Guard: Prevent re-push of documents that arrived via incoming MDM
    if (!empty($GLOBALS['_mdm_receiving_in_progress'])) {
        return;
    }

    $logger = new SystemLogger();

    try {
        // Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        // Generate the MDM^T02 message
        require_once(__DIR__ . "/../interface/orders/gen_hl7_mdm.inc.php");
        require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

        $hl7_out = '';
        $err = gen_hl7_mdm($event->getDocumentId(), $ppid, $hl7_out);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "MDM push: HL7 generation failed - " . $err,
                ['error' => $err, 'document_id' => $event->getDocumentId()]
            );
            return;
        }

        // Send via the existing send mechanism (MLLP, WHTTP, etc.)
        $err = send_hl7_order($ppid, $hl7_out, 'mdm_doc_push');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "MDM push: transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'document_id' => $event->getDocumentId()]
            );
            return;
        }

        // Log success
        EventAuditLogger::instance()->newEvent(
            "mdm_doc_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "MDM^T02 sent - Document ID: " . $event->getDocumentId() .
            ", Patient: " . $event->getPatientId() .
            ", Provider: $ppid" .
            ", File: " . $event->getFilename()
        );

        $logger->debug(
            "MDM push: successfully sent MDM^T02",
            [
                'document_id' => $event->getDocumentId(),
                'patient_id' => $event->getPatientId(),
                'filename' => $event->getFilename()
            ]
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "MDM push: unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'document_id' => $event->getDocumentId()]
        );
    }
}

/**
 * Listener callback for document replacement events.
 * Generates and sends MDM^T10 if conditions are met.
 *
 * @param PatientDocumentReplaceEvent $event The document replace event.
 */
function mdm_push_on_document_replace(PatientDocumentReplaceEvent $event): void
{
    // Guard: Is MDM push enabled?
    if (empty($GLOBALS['mdm_push_enabled'])) {
        return;
    }

    // Guard: Is a provider configured?
    $ppid = (int)($GLOBALS['mdm_push_provider_id'] ?? 0);
    if ($ppid <= 0) {
        return;
    }

    // Guard: Check category filter (if set)
    $allowed_categories = trim($GLOBALS['mdm_push_category_ids'] ?? '');
    if (!empty($allowed_categories)) {
        $cat_list = array_map('intval', explode(',', $allowed_categories));
        if (!in_array($event->getCategoryId(), $cat_list)) {
            return; // This category is not configured for MDM push
        }
    }

    // Guard: Skip non-patient documents
    if ($event->getPatientId() <= 0) {
        return;
    }

    // Guard: Prevent re-push of documents that arrived via incoming MDM
    if (!empty($GLOBALS['_mdm_receiving_in_progress'])) {
        return;
    }

    $logger = new SystemLogger();

    try {
        // Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        // Generate the MDM^T10 message (document replacement)
        require_once(__DIR__ . "/../interface/orders/gen_hl7_mdm.inc.php");
        require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

        $hl7_out = '';
        $err = gen_hl7_mdm($event->getDocumentId(), $ppid, $hl7_out, 'MDM^T10');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "MDM replace push: HL7 generation failed - " . $err,
                ['error' => $err, 'document_id' => $event->getDocumentId()]
            );
            return;
        }

        // Send via the existing send mechanism (MLLP, WHTTP, etc.)
        $err = send_hl7_order($ppid, $hl7_out, 'mdm_doc_push');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "MDM replace push: transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'document_id' => $event->getDocumentId()]
            );
            return;
        }

        // Log success
        EventAuditLogger::instance()->newEvent(
            "mdm_doc_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "MDM^T10 sent - Document ID: " . $event->getDocumentId() .
            ", Patient: " . $event->getPatientId() .
            ", Provider: $ppid" .
            ", File: " . $event->getFilename()
        );

        $logger->debug(
            "MDM push: successfully sent MDM^T10",
            [
                'document_id' => $event->getDocumentId(),
                'patient_id' => $event->getPatientId(),
                'filename' => $event->getFilename()
            ]
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "MDM replace push: unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'document_id' => $event->getDocumentId()]
        );
    }
}
