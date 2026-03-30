# ADT & SIU Patient/Appointment Push - Implementation Documentation

## Overview

This feature adds **automatic outbound HL7 ADT (Admit/Discharge/Transfer) and SIU (Scheduling Information Unsolicited)** message pushing to OpenEMR.

- **ADT Push**: When patients are created or updated, OpenEMR generates an **ADT^A04** (Register) or **ADT^A08** (Update) HL7 message and transmits it via **MLLP TCP** to a configured endpoint (OIE/Mirth Connect), which forwards it to downstream systems like eClinicalWorks (eCW).

- **SIU Push**: When appointments are created, rescheduled, or cancelled, OpenEMR generates an **SIU^S12** (New), **SIU^S13** (Reschedule), or **SIU^S15** (Cancel) HL7 message and transmits it via **MLLP TCP** to a configured endpoint.

Both features are independently toggle-able via **Admin > Globals > Connectors** settings, following the same pattern as the existing MDM push feature.

---

## Data Flow

### ADT (Patient Demographics)

```
┌──────────────┐    Event      ┌──────────────┐  gen_hl7_adt  ┌──────────────┐
│  OpenEMR UI  │──────────────>│  ADT Push    │──────────────>│ send_hl7     │
│  (Create/    │  Dispatcher   │  Listener    │  ADT^A04/A08  │ _order()     │
│   Edit Pt)   │               │              │               │ (MLLP)       │
└──────────────┘               └──────────────┘               └──────┬───────┘
                                                                      │ MLLP
                                                                      v
┌──────────────┐   MLLP/TCP   ┌──────────────┐   MLLP/TCP   ┌──────────────┐
│  eCW         │<─────────────│     OIE      │<─────────────│   OpenEMR    │
│  (Port 10005)│              │  CH-F ADT    │              │              │
│              │─────────────>│  (Port 6672) │              │              │
│  ACK         │              │              │              │              │
└──────────────┘              └──────────────┘              └──────────────┘
```

### SIU (Appointment Scheduling)

```
┌──────────────┐    Event      ┌──────────────┐  gen_hl7_siu  ┌──────────────┐
│  OpenEMR UI  │──────────────>│  SIU Push    │──────────────>│ send_hl7     │
│  (Create/    │  Dispatcher   │  Listener    │  SIU^S12/     │ _order()     │
│   Edit/Del   │               │              │  S13/S15      │ (MLLP)       │
│   Appt)      │               │              │               │              │
└──────────────┘               └──────────────┘               └──────┬───────┘
                                                                      │ MLLP
                                                                      v
┌──────────────┐   MLLP/TCP   ┌──────────────┐   MLLP/TCP   ┌──────────────┐
│  eCW         │<─────────────│     OIE      │<─────────────│   OpenEMR    │
│  (Port 10007)│              │  CH-G SIU    │              │              │
│              │─────────────>│  (Port 6673) │              │              │
│  ACK         │              │              │              │              │
└──────────────┘              └──────────────┘              └──────────────┘
```

### Step-by-Step Flow (ADT)

1. **User creates or updates a patient** via the OpenEMR UI or API
2. `PatientService::insertPatient()` or `databaseUpdate()` dispatches `PatientCreatedEvent` / `PatientUpdatedEvent`
3. The **ADT push listener** (`adt_push_on_patient_created()` / `adt_push_on_patient_updated()`) catches the event
4. **Guard checks** run: Is ADT push enabled? Is a provider configured? Does the patient have a valid pid?
5. `gen_hl7_adt()` builds the **ADT^A04** (or A08) HL7 message with segments: MSH, EVN, PID, PV1
6. `send_hl7_order()` transmits the message via **MLLP TCP** to the configured procedure provider endpoint
7. **OIE channel** (CH-F) receives the message on port 6672, logs all segments, and forwards to eCW on port 10005
8. **eCW** receives the forwarded message and returns an ACK

### Step-by-Step Flow (SIU)

1. **User creates, updates, or deletes an appointment** via the OpenEMR calendar UI, REST API, or FHIR API
2. `AppointmentService::insert()`, `update()`, or `deleteAppointmentRecord()` dispatches the corresponding event
   - Calendar UI path (`add_edit_event.php`) also dispatches `AppointmentCreatedEvent` directly
3. The **SIU push listener** catches the event (`siu_push_on_appointment_created()`, `_updated()`, or `_deleted()`)
4. **Guard checks** run: Is SIU push enabled? Is a provider configured? Is the appointment eid valid?
5. For create/update: `gen_hl7_siu()` loads appointment data from DB and builds the SIU message
   - For delete: `gen_hl7_siu_from_data()` uses pre-deletion data captured before the DB record was removed
6. `send_hl7_order()` transmits the message via **MLLP TCP**
7. **OIE channel** (CH-G) receives on port 6673, logs all segments, forwards to eCW on port 10007

---

## HL7 Message Structures

### ADT^A04 / ADT^A08 Message Structure

#### MSH - Message Header
```
MSH|^~\&|<send_app>|<send_fac>|<recv_app>|<recv_fac>|<timestamp>||ADT^A04|<ctrl_id>|P|2.3
```

#### EVN - Event Type
```
EVN|A04|<timestamp>
```

#### PID - Patient Identification
```
PID|1|<pid>|<pid>||<lname>^<fname>^<mname>||<DOB>|<sex>|||<street>^^<city>^<state>^<zip>||<phone_home>|<phone_biz>|||||<SSN>
```

#### PV1 - Patient Visit
```
PV1|1|O
```

| Event Type | Trigger | Description |
|------------|---------|-------------|
| `ADT^A04` | Patient created | Register new patient |
| `ADT^A08` | Patient updated | Update patient demographics |

---

### SIU^S12 / SIU^S13 / SIU^S15 Message Structure

#### MSH - Message Header
```
MSH|^~\&|<send_app>|<send_fac>|<recv_app>|<recv_fac>|<timestamp>||SIU^S12|<ctrl_id>|P|2.3
```

#### SCH - Scheduling Activity Information
```
SCH|<pc_eid>||||||<reason>|<catid>^<category_name>|<duration>^min|min|^^<duration>^<start>^<end>|<npi>^<provider_lname>^<provider_fname>||||<npi>^<provider_lname>^<provider_fname>||||||||<status>
```

#### PID - Patient Identification
```
PID|1|<pid>|<pid>||<lname>^<fname>^<mname>||<DOB>|<sex>|||<street>^^<city>^<state>^<zip>||<phone_home>|<phone_biz>
```

#### PV1 - Patient Visit
```
PV1|1|O
```

#### AIG - General Resource (Provider)
```
AIG|1||<npi>^<provider_lname>^<provider_fname>
```

#### AIL - Location Resource
```
AIL|1||<facility_name>
```

| Event Type | Trigger | Description |
|------------|---------|-------------|
| `SIU^S12` | Appointment created | New appointment |
| `SIU^S13` | Appointment updated | Rescheduled appointment |
| `SIU^S15` | Appointment deleted/cancelled | Cancelled appointment |

---

## Changes Made

### New Files (7 files)

#### 1. `src/Events/Appointments/AppointmentCreatedEvent.php`
Symfony event class fired after appointment creation.
- Event constant: `EVENT_HANDLE = 'appointment.created'`
- Constructor: `(int $eid, int $pid, array $appointmentData)`
- Getters: `getEid()`, `getPid()`, `getAppointmentData()`

#### 2. `src/Events/Appointments/AppointmentUpdatedEvent.php`
Symfony event class fired after appointment update.
- Event constant: `EVENT_HANDLE = 'appointment.updated'`
- Constructor: `(int $eid, array $dataBeforeUpdate, array $newAppointmentData)`
- Getters: `getEid()`, `getDataBeforeUpdate()`, `getNewAppointmentData()`

#### 3. `src/Events/Appointments/AppointmentDeletedEvent.php`
Symfony event class fired after appointment deletion. Contains pre-deletion data since the DB record is gone by the time the listener runs.
- Event constant: `EVENT_HANDLE = 'appointment.deleted'`
- Constructor: `(int $eid, array $appointmentData)` — data captured BEFORE deletion
- Getters: `getEid()`, `getAppointmentData()`

#### 4. `interface/orders/gen_hl7_adt.inc.php`
ADT^A04/A08 HL7 message generator.
- Function: `gen_hl7_adt($pid, $ppid, $event_type, &$out)`
- Reuses HL7 helpers from `gen_hl7_order.inc.php`: `hl7Text()`, `hl7Date()`, `hl7Sex()`, `hl7Phone()`, `hl7Zip()`, `hl7SSN()`
- Queries: `patient_data`, `procedure_providers`
- Segments: MSH, EVN, PID, PV1

#### 5. `interface/orders/gen_hl7_siu.inc.php`
SIU^S12/S13/S15 HL7 message generator.
- Function: `gen_hl7_siu($eid, $ppid, $event_type, &$out)` — loads data from DB
- Function: `gen_hl7_siu_from_data($row, $ppid, $event_type, &$out)` — builds from pre-loaded array (needed for delete events when the DB record is already gone)
- Reuses HL7 helpers from `gen_hl7_order.inc.php`
- Queries: `openemr_postcalendar_events` JOIN `patient_data` JOIN `users` JOIN `facility` JOIN `openemr_postcalendar_categories`
- Segments: MSH, SCH, PID, PV1, AIG, AIL

#### 6. `library/adt_push_listener.php`
ADT event listener (mirrors the existing `mdm_push_listener.php` pattern).
- `adt_push_on_patient_created(PatientCreatedEvent $event)` — generates ADT^A04, sends via `send_hl7_order()`
- `adt_push_on_patient_updated(PatientUpdatedEvent $event)` — generates ADT^A08, sends via `send_hl7_order()`
- Guard checks: `adt_push_enabled`, `adt_push_provider_id` > 0, valid pid
- Logging: `EventAuditLogger` with event type `adt_patient_push`, `SystemLogger` for errors

#### 7. `library/siu_push_listener.php`
SIU event listener (mirrors the existing `mdm_push_listener.php` pattern).
- `siu_push_on_appointment_created(AppointmentCreatedEvent $event)` — generates SIU^S12
- `siu_push_on_appointment_updated(AppointmentUpdatedEvent $event)` — generates SIU^S13
- `siu_push_on_appointment_deleted(AppointmentDeletedEvent $event)` — generates SIU^S15 using `gen_hl7_siu_from_data()` with pre-deletion data from the event
- Guard checks: `siu_push_enabled`, `siu_push_provider_id` > 0, valid eid
- Logging: `EventAuditLogger` with event type `siu_appt_push`, `SystemLogger` for errors

### Modified Files (4 files)

#### 8. `library/globals.inc.php`
Added 4 global settings in the Connectors section (after `mdm_push_category_ids`):

| Setting | Type | Default | Description |
|---------|------|---------|-------------|
| `adt_push_enabled` | bool | `'0'` | Master enable/disable for ADT push |
| `adt_push_provider_id` | text | `''` | Procedure provider ID (ppid) for ADT MLLP endpoint |
| `siu_push_enabled` | bool | `'0'` | Master enable/disable for SIU push |
| `siu_push_provider_id` | text | `''` | Procedure provider ID (ppid) for SIU MLLP endpoint |

#### 9. `src/Services/PatientService.php`
**Constructor** — Registers ADT push listeners via static flag:
```php
static $adtListenerRegistered = false;
if (!$adtListenerRegistered && !empty($GLOBALS['adt_push_enabled'])) {
    require_once($GLOBALS['fileroot'] . "/library/adt_push_listener.php");
    $this->getEventDispatcher()->addListener(PatientCreatedEvent::EVENT_HANDLE, 'adt_push_on_patient_created');
    $this->getEventDispatcher()->addListener(PatientUpdatedEvent::EVENT_HANDLE, 'adt_push_on_patient_updated');
    $adtListenerRegistered = true;
}
```

The `static $adtListenerRegistered` flag prevents double-registration across multiple `PatientService` instantiations. Listeners hook into the existing `PatientCreatedEvent` and `PatientUpdatedEvent` dispatches that were already present in `insertPatient()` and `databaseUpdate()`.

#### 10. `src/Services/AppointmentService.php`
Three modifications:

**a) Constructor** — Registers SIU push listeners:
```php
static $siuListenerRegistered = false;
if (!$siuListenerRegistered && !empty($GLOBALS['siu_push_enabled'])) {
    require_once($GLOBALS['fileroot'] . "/library/siu_push_listener.php");
    $this->getEventDispatcher()->addListener(AppointmentCreatedEvent::EVENT_HANDLE, 'siu_push_on_appointment_created');
    $this->getEventDispatcher()->addListener(AppointmentUpdatedEvent::EVENT_HANDLE, 'siu_push_on_appointment_updated');
    $this->getEventDispatcher()->addListener(AppointmentDeletedEvent::EVENT_HANDLE, 'siu_push_on_appointment_deleted');
    $siuListenerRegistered = true;
}
```

**b) `insert()` method** — Dispatches `AppointmentCreatedEvent` after successful insert:
```php
if ($results) {
    $appointmentData = $this->getAppointment($results);
    if (!empty($appointmentData)) {
        $createdEvent = new AppointmentCreatedEvent($results, $pid, $appointmentData[0]);
        $this->getEventDispatcher()->dispatch($createdEvent, AppointmentCreatedEvent::EVENT_HANDLE);
    }
}
```

**c) `update()` method** — Dispatches `AppointmentUpdatedEvent` with before/after data:
```php
$updatedEvent = new AppointmentUpdatedEvent($eid, $existingAppointment[0], $updatedRecords[0]);
$this->getEventDispatcher()->dispatch($updatedEvent, AppointmentUpdatedEvent::EVENT_HANDLE);
```

**d) `deleteAppointmentRecord()` method** — Captures pre-deletion data and dispatches `AppointmentDeletedEvent`:
```php
// Data captured BEFORE the DELETE query
if (!empty($appointmentData)) {
    $deletedEvent = new AppointmentDeletedEvent($eid, $appointmentData[0]);
    $this->getEventDispatcher()->dispatch($deletedEvent, AppointmentDeletedEvent::EVENT_HANDLE);
}
```

#### 11. `interface/main/calendar/add_edit_event.php`
The calendar UI creates appointments via `InsertEvent()` in `library/encounter_events.inc.php`, which bypasses `AppointmentService::insert()`. Two dispatch blocks were added to ensure SIU push fires for calendar-UI appointments:

**Import added:**
```php
use OpenEMR\Events\Appointments\AppointmentCreatedEvent;
```

**Multi-provider path** (after existing `AppointmentSetEvent` dispatch):
```php
if ($e2f > 0 && !empty($GLOBALS['siu_push_enabled'])) {
    $appointmentService = new \OpenEMR\Services\AppointmentService();
    $apptData = $appointmentService->getAppointment($e2f);
    if (!empty($apptData)) {
        $createdEvent = new AppointmentCreatedEvent($e2f, (int)($_POST['form_pid'] ?? 0), $apptData[0]);
        $eventDispatcher->dispatch($createdEvent, AppointmentCreatedEvent::EVENT_HANDLE);
    }
}
```

**Single-provider path** (same pattern with `$eid`).

---

## Architecture Summary

```
Patient Created/Updated
  |
  v
PatientService::insertPatient() / databaseUpdate()
  |-- dispatches PatientCreatedEvent / PatientUpdatedEvent
       |
       v
  adt_push_on_patient_created/updated()          [library/adt_push_listener.php]
       |
       v
  gen_hl7_adt($pid, $ppid, 'A04'/'A08', $out)   [interface/orders/gen_hl7_adt.inc.php]
       |
       v
  send_hl7_order($ppid, $hl7, ...)               [interface/orders/gen_hl7_order.inc.php]
       |
       v
  OIE CH-F (port 6672) --> eCW (10.7.106.3:10005)


Appointment Created (via AppointmentService or Calendar UI)
  |
  v
AppointmentService::insert()  OR  add_edit_event.php
  |-- dispatches AppointmentCreatedEvent
       |
       v
  siu_push_on_appointment_created()              [library/siu_push_listener.php]
       |
       v
  gen_hl7_siu($eid, $ppid, 'S12', $out)         [interface/orders/gen_hl7_siu.inc.php]
       |
       v
  send_hl7_order($ppid, $hl7, ...)
       |
       v
  OIE CH-G (port 6673) --> eCW (10.7.106.3:10007)


Appointment Updated
  |
  v
AppointmentService::update()
  |-- dispatches AppointmentUpdatedEvent
       --> siu_push_on_appointment_updated() --> gen_hl7_siu(..., 'S13', ...) --> SIU^S13


Appointment Deleted
  |
  v
AppointmentService::deleteAppointmentRecord()
  |-- captures data BEFORE deletion
  |-- dispatches AppointmentDeletedEvent (with pre-deletion data)
       --> siu_push_on_appointment_deleted() --> gen_hl7_siu_from_data(..., 'S15', ...) --> SIU^S15
```

---

## Configuration Guide

### 1. Create Procedure Providers

Go to **Procedures > Providers > Add New** and create two providers:

#### ADT Endpoint

| Field | Value |
|-------|-------|
| Name | `ADT Push Endpoint` |
| Protocol | `MLLP` |
| Remote Host | `host.docker.internal:6672` (dev) or OIE host:port (prod) |
| Sending App | Your app ID (e.g., `OpenEMR`) |
| Sending Facility | Your facility ID (e.g., `DoctorsExpress`) |
| Receiving App | Target app ID (e.g., `OIE`) |
| Receiving Facility | Target facility ID (e.g., `eCW`) |
| DorP | `P` (Production) |

Note the **ppid** after saving.

#### SIU Endpoint

| Field | Value |
|-------|-------|
| Name | `SIU Push Endpoint` |
| Protocol | `MLLP` |
| Remote Host | `host.docker.internal:6673` (dev) or OIE host:port (prod) |
| Sending App | Same as ADT |
| Sending Facility | Same as ADT |
| Receiving App | Same as ADT |
| Receiving Facility | Same as ADT |
| DorP | `P` (Production) |

Note the **ppid** after saving.

### 2. Enable Pushes in Globals

Go to **Administration > Globals > Connectors**:

| Setting | Value |
|---------|-------|
| Enable ADT Patient Push | **Checked** |
| ADT Push Procedure Provider ID | The ppid from ADT endpoint (e.g., `3`) |
| Enable SIU Appointment Push | **Checked** |
| SIU Push Procedure Provider ID | The ppid from SIU endpoint (e.g., `4`) |

### 3. Trigger Messages

- **ADT^A04**: Create a new patient via the OpenEMR UI
- **ADT^A08**: Edit an existing patient's demographics
- **SIU^S12**: Create a new appointment via the calendar or FHIR API
- **SIU^S13**: Update/reschedule an appointment
- **SIU^S15**: Delete or cancel an appointment

---

## OIE Channels

### CH-F: ADT Patient Push

**File**: `oie/channels/CH-F_MLLP_ADT_Patient_OpenEMR_Receiver.xml`

| Property | Value |
|----------|-------|
| Channel ID | `ch-f-mllp-adt-patient-openemr` |
| Channel Name | `CH-F_MLLP_ADT_Patient_OpenEMR_Receiver` |
| Source | TCP Listener (MLLP) on port **6672** |
| Destination | TCP Sender (MLLP) to `10.7.106.3:10005` (eCW live) |
| Data Type | HL7V2 |
| Queue | Enabled (retry 3x, 5s interval) |

**Source transformer** logs: MSH (type, control ID, sending/receiving apps), EVN (event type with labels: A04=Register, A08=Update, A11=Cancel), PID (full demographics including address, phone, masked SSN), PV1 (patient class), and the raw HL7 message segment-by-segment.

**Destination transformer** logs the forward action with patient details.

**Response transformer** parses the ACK from eCW and logs accept (AA), error (AE), or reject (AR) status.

### CH-G: SIU Appointment Push

**File**: `oie/channels/CH-G_MLLP_SIU_Appointments_OpenEMR_Receiver.xml`

| Property | Value |
|----------|-------|
| Channel ID | `ch-g-mllp-siu-appt-openemr-receiver` |
| Channel Name | `CH-G_MLLP_SIU_Appt_OpenEMR_Receiver` |
| Source | TCP Listener (MLLP) on port **6673** |
| Destination | TCP Sender (MLLP) to `10.7.106.3:10007` (eCW live) |
| Data Type | HL7V2 |
| Queue | Enabled (retry 3x, 5s interval) |

**Source transformer** logs: MSH, SCH (appointment ID, type, duration, start/end times, provider, reason), PID, PV1, AIG (provider resource with NPI), AIL (facility/location), and the raw HL7 message.

**Destination transformer** logs the forward action.

**Response transformer** parses the ACK from eCW.

### Docker Port Mappings

Both ports are mapped in `docker-compose.yml`:

```yaml
ports:
  - "6672:6672"   # CH-F ADT
  - "6673:6673"   # CH-G SIU
```

### Importing Channels to OIE

**Important constraints** (OIE PostgreSQL database limits):
- `channel_id` is `varchar(36)` — IDs must be 36 chars or fewer
- `name` is `varchar(40)` — names must be 40 chars or fewer

Import via OIE REST API:
```bash
# Import CH-F (ADT)
curl -X POST "http://localhost:8443/api/channels" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  -u admin:admin \
  -d @oie/channels/CH-F_MLLP_ADT_Patient_OpenEMR_Receiver.xml

# Import CH-G (SIU)
curl -X POST "http://localhost:8443/api/channels" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  -u admin:admin \
  -d @oie/channels/CH-G_MLLP_SIU_Appointments_OpenEMR_Receiver.xml

# Deploy all channels
curl -X POST "http://localhost:8443/api/channels/_redeployAll" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  -u admin:admin
```

Or import manually via the OIE web GUI.

---

## Testing

### ADT Testing

```bash
# Create a patient in OpenEMR, then check OIE logs:
docker logs oie 2>&1 | grep "\[CH-F\]" | tail -30

# Expected log output:
# [CH-F][ADT] NEW PATIENT MESSAGE RECEIVED VIA MLLP
# [CH-F][MSH] Type: ADT^A04 | CtrlID: ADT000000011234 | From: OpenEMR/DoctorsExpress | ...
# [CH-F][EVN] Event: A04 | Time: 20260327...
# [CH-F][PID] Patient: Khan, Abraham | MRN: 1 | DOB: 19900101 | Sex: M
# [CH-F][PV1] Patient Class: O (O=Outpatient, I=Inpatient)
```

### SIU Testing

```bash
# Create an appointment, then check OIE logs:
docker logs oie 2>&1 | grep "\[CH-G\]" | tail -30

# Expected log output:
# [CH-G][SIU] NEW APPOINTMENT MESSAGE RECEIVED VIA MLLP
# [CH-G][MSH] Type: SIU^S12 | CtrlID: SIU000000051234 | ...
# [CH-G][SCH] Appt ID: 5 | Type: Office Visit (5) | Duration: 15 min
# [CH-G][SCH] Start: 20260401090000 | End: 20260401091500
# [CH-G][SCH] Provider: Admin Administrator (NPI: 1234567890)
# [CH-G][PID] Patient: Khan, Abraham | MRN: 1 | DOB: 19900101 | Sex: M
# [CH-G][AIG] Provider Resource: Admin Administrator (NPI: 1234567890)
# [CH-G][AIL] Location: Doctors Express
```

### SIU via FHIR API

```bash
# Create appointment via FHIR POST
curl -X POST "http://localhost:8300/apis/default/fhir/Appointment" \
  -H "Authorization: Bearer <token>" \
  -H "Content-Type: application/fhir+json" \
  -d '{
    "resourceType": "Appointment",
    "status": "proposed",
    "start": "2026-04-02T09:00:00+00:00",
    "end": "2026-04-02T09:15:00+00:00",
    "participant": [{
      "actor": {"reference": "Patient/<uuid>", "type": "Patient"},
      "status": "accepted"
    }]
  }'
# Should trigger SIU^S12 through the listener
```

### Mock eCW Server

For local testing before connecting to live eCW:

```bash
# Start mock server (listens on ports 10099, 10005, 10007):
cd healthcare_setup/scripts/
python3 mock_ecw_mllp_server.py

# Accepts ORM^O01, MDM^T02, ADT^A04/A08, SIU^S12/S13/S15
# Parses and displays all segments with colored output
```

### Verification Checklist

| Test | Expected Result |
|------|----------------|
| ADT push disabled + create patient | No MLLP message sent |
| ADT push enabled + create patient | ADT^A04 received at port 6672 |
| ADT push enabled + update patient | ADT^A08 received at port 6672 |
| SIU push disabled + create appointment | No MLLP message sent |
| SIU push enabled + create appointment (calendar UI) | SIU^S12 received at port 6673 |
| SIU push enabled + create appointment (FHIR API) | SIU^S12 received at port 6673 |
| SIU push enabled + update appointment | SIU^S13 received at port 6673 |
| SIU push enabled + delete appointment | SIU^S15 received at port 6673 (with pre-deletion data) |
| Unreachable endpoint | Graceful error logging, no crash |
| Audit log entries | `adt_patient_push` and `siu_appt_push` event types |

---

## Troubleshooting

### Patient created/updated but no ADT message

- Verify globals: `adt_push_enabled` = true, `adt_push_provider_id` has a valid ppid
- Ensure the procedure provider exists with Protocol = MLLP and correct Remote Host
- Check OpenEMR container logs: `docker logs development-easy-openemr-1 2>&1 | tail -30`

### Appointment created but no SIU message

- Verify globals: `siu_push_enabled` = true, `siu_push_provider_id` has a valid ppid
- Calendar UI path: Ensure `add_edit_event.php` dispatches `AppointmentCreatedEvent` (check the two dispatch blocks)
- FHIR/REST API path: Ensure `AppointmentService::insert()` dispatches the event after `sqlInsert`

### SIU^S15 (delete) has missing patient/provider data

- The delete listener uses pre-deletion data captured BEFORE the DELETE query runs. If the appointment data is empty at capture time, check that `$this->getAppointment($eid)` returns data before deletion.

### Connection refused / MLLP timeout

- For Docker: use `host.docker.internal` for cross-container communication, not `localhost`
- Verify OIE is running and the correct ports are mapped in `docker-compose.yml`
- Check firewall/port accessibility: `nc -z host.docker.internal 6672`

### OIE channel import 500 error

- Channel ID must be <= 36 characters (`channel_id varchar(36)` in PostgreSQL)
- Channel name must be <= 40 characters (`name varchar(40)` in PostgreSQL)
- XML structure must match OIE expected format: empty `<pluginProperties/>`, no `version` attribute on `MLLPModeProperties`, `<serverMode>false</serverMode>` on destination

### Audit log verification

```sql
-- Check ADT push audit entries
SELECT * FROM log WHERE event = 'adt_patient_push' ORDER BY date DESC LIMIT 10;

-- Check SIU push audit entries
SELECT * FROM log WHERE event = 'siu_appt_push' ORDER BY date DESC LIMIT 10;
```

---

## Live eCW Configuration

The OIE channels are currently configured to forward to the live eCW server:

| Channel | Destination | Host | Port |
|---------|-------------|------|------|
| CH-F (ADT) | Forward to eCW (ADT) | `10.7.106.3` | `10005` |
| CH-G (SIU) | Forward to eCW (SIU) | `10.7.106.3` | `10007` |

To switch back to the mock server for testing, update the `<remoteAddress>` and `<remotePort>` in the channel XML files and re-import/redeploy.
