<?php

/**
 * AppointmentDeletedEvent
 *
 * This event is fired after an appointment has been deleted so modules can
 * listen for deletion of an appointment and perform additional processing
 * (e.g., sending SIU^S15 HL7 messages).
 *
 * The event carries the appointment data captured BEFORE deletion, since
 * the record no longer exists in the database at dispatch time.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Events\Appointments;

use Symfony\Contracts\EventDispatcher\Event;

class AppointmentDeletedEvent extends Event
{
    /**
     * This event is triggered after an appointment has been deleted.
     */
    const EVENT_HANDLE = 'appointment.deleted';

    private int $eid;
    private array $appointmentData;

    /**
     * @param int   $eid             The appointment event ID (pc_eid).
     * @param array $appointmentData The appointment data captured BEFORE deletion.
     */
    public function __construct(int $eid, array $appointmentData)
    {
        $this->eid = $eid;
        $this->appointmentData = $appointmentData;
    }

    public function getEid(): int
    {
        return $this->eid;
    }

    public function getAppointmentData(): array
    {
        return $this->appointmentData;
    }
}
