<?php

/**
 * BillingChargeCreatedEvent
 *
 * This event is fired after a billing charge has been created (via the Fee Sheet)
 * so modules can listen for new charges and perform additional processing
 * (e.g., sending DFT^P03 HL7 messages to external billing systems).
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Events\Billing;

use Symfony\Contracts\EventDispatcher\Event;

class BillingChargeCreatedEvent extends Event
{
    /**
     * This event is triggered after a new billing charge has been created.
     */
    const EVENT_HANDLE = 'billing.charge.created';

    private int $billingId;
    private int $pid;
    private int $encounterId;
    private array $billingData;

    /**
     * @param int   $billingId   The billing row ID returned by sqlInsert.
     * @param int   $pid         The patient ID.
     * @param int   $encounterId The encounter ID.
     * @param array $billingData The billing data (code_type, code, code_text, fee, units, modifier, justify, etc.).
     */
    public function __construct(int $billingId, int $pid, int $encounterId, array $billingData)
    {
        $this->billingId = $billingId;
        $this->pid = $pid;
        $this->encounterId = $encounterId;
        $this->billingData = $billingData;
    }

    public function getBillingId(): int
    {
        return $this->billingId;
    }

    public function getPid(): int
    {
        return $this->pid;
    }

    public function getEncounterId(): int
    {
        return $this->encounterId;
    }

    public function getBillingData(): array
    {
        return $this->billingData;
    }
}
