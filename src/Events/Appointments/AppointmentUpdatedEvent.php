<?php

/**
 * AppointmentUpdatedEvent
 *
 * This event is fired after an appointment has been updated so modules can
 * listen for changes in appointment data and perform additional processing
 * (e.g., sending SIU^S13 HL7 messages).
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Events\Appointments;

use Symfony\Contracts\EventDispatcher\Event;

class AppointmentUpdatedEvent extends Event
{
    /**
     * This event is triggered after an appointment has been updated.
     */
    const EVENT_HANDLE = 'appointment.updated';

    private int $eid;
    private array $dataBeforeUpdate;
    private array $newAppointmentData;

    /**
     * @param int   $eid                The appointment event ID (pc_eid).
     * @param array $dataBeforeUpdate   The appointment data before the update.
     * @param array $newAppointmentData The appointment data after the update.
     */
    public function __construct(int $eid, array $dataBeforeUpdate, array $newAppointmentData)
    {
        $this->eid = $eid;
        $this->dataBeforeUpdate = $dataBeforeUpdate;
        $this->newAppointmentData = $newAppointmentData;
    }

    public function getEid(): int
    {
        return $this->eid;
    }

    public function getDataBeforeUpdate(): array
    {
        return $this->dataBeforeUpdate;
    }

    public function getNewAppointmentData(): array
    {
        return $this->newAppointmentData;
    }
}
