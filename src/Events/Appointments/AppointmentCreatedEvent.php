<?php

/**
 * AppointmentCreatedEvent
 *
 * This event is fired after an appointment has been created so modules can
 * listen for creation of an appointment and perform additional processing
 * (e.g., sending SIU^S12 HL7 messages).
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Events\Appointments;

use Symfony\Contracts\EventDispatcher\Event;

class AppointmentCreatedEvent extends Event
{
    /**
     * This event is triggered after a new appointment has been created.
     */
    const EVENT_HANDLE = 'appointment.created';

    private int $eid;
    private int $pid;
    private array $appointmentData;

    /**
     * @param int   $eid             The appointment event ID (pc_eid).
     * @param int   $pid             The patient ID.
     * @param array $appointmentData The full appointment data array.
     */
    public function __construct(int $eid, int $pid, array $appointmentData)
    {
        $this->eid = $eid;
        $this->pid = $pid;
        $this->appointmentData = $appointmentData;
    }

    public function getEid(): int
    {
        return $this->eid;
    }

    public function getPid(): int
    {
        return $this->pid;
    }

    public function getAppointmentData(): array
    {
        return $this->appointmentData;
    }
}
