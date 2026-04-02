<?php

/**
 * DFT Push Listener - Handles pushing DFT^P03 HL7 messages.
 *
 * Registers listener for BillingChargeCreatedEvent. When a billing charge is
 * created via the Fee Sheet, it generates and sends a DFT^P03 HL7 message via
 * MLLP or WHTTP to the configured procedure provider endpoint.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Events\Billing\BillingChargeCreatedEvent;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\SystemLogger;

/**
 * Listener callback for billing charge creation events.
 * Generates and sends DFT^P03 (Post Detail Financial Transaction) if conditions are met.
 *
 * @param BillingChargeCreatedEvent $event The billing charge creation event.
 */
function dft_push_on_billing_created(BillingChargeCreatedEvent $event): void
{
    // Guard: Is DFT push enabled?
    if (empty($GLOBALS['dft_push_enabled'])) {
        return;
    }

    // Guard: Prevent re-push of charges that arrived via incoming DFT
    if (!empty($GLOBALS['_dft_receiving_in_progress'])) {
        return;
    }

    // Guard: Is a provider configured?
    $ppid = (int)($GLOBALS['dft_push_provider_id'] ?? 0);
    if ($ppid <= 0) {
        return;
    }

    // Guard: Must have valid pid and encounter
    if ($event->getPid() <= 0 || $event->getEncounterId() <= 0) {
        return;
    }

    $logger = new SystemLogger();

    try {
        // Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
        global $webserver_root;
        if (empty($webserver_root)) {
            $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__);
        }

        // Generate the DFT^P03 message
        require_once(__DIR__ . "/../interface/orders/gen_hl7_dft.inc.php");
        require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

        $hl7_out = '';
        $err = gen_hl7_dft($event->getPid(), $event->getEncounterId(), $ppid, $hl7_out);
        if (!empty($err)) {
            $logger->errorLogCaller(
                "DFT push: HL7 generation failed - " . $err,
                ['error' => $err, 'pid' => $event->getPid(), 'encounter' => $event->getEncounterId()]
            );
            return;
        }

        // Send via the existing send mechanism (MLLP, WHTTP, etc.)
        $err = send_hl7_order($ppid, $hl7_out, 'dft_charge_push');
        if (!empty($err)) {
            $logger->errorLogCaller(
                "DFT push: transmission failed - " . $err,
                ['error' => $err, 'ppid' => $ppid, 'pid' => $event->getPid()]
            );
            return;
        }

        // Log success
        EventAuditLogger::instance()->newEvent(
            "dft_charge_push",
            $_SESSION['authUser'] ?? 'system',
            $_SESSION['authProvider'] ?? '',
            1,
            "DFT^P03 sent - Patient PID: " . $event->getPid() .
            ", Encounter: " . $event->getEncounterId() .
            ", Billing ID: " . $event->getBillingId() .
            ", Provider: $ppid"
        );

        $logger->debug(
            "DFT push: successfully sent DFT^P03",
            [
                'pid' => $event->getPid(),
                'encounter' => $event->getEncounterId(),
                'billing_id' => $event->getBillingId(),
                'ppid' => $ppid
            ]
        );
    } catch (\Exception $e) {
        $logger->errorLogCaller(
            "DFT push: unexpected error - " . $e->getMessage(),
            ['exception' => $e->getMessage(), 'pid' => $event->getPid()]
        );
    }
}
