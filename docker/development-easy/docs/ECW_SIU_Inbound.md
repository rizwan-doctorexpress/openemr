# eCW SIU Inbound Integration (OpenEMR -> OIE -> eCW)

> **Last updated:** June 17, 2026
>
> **Status:** Tested end-to-end on Local Dev environment — working (S12, S13, S15)

## Overview

This document covers the **SIU Inbound to eCW** interface — OpenEMR sends HL7 SIU (Scheduling Information Unsolicited) messages to OIE, which forwards them to eCW for synchronizing appointment data. When a clinician books, reschedules, or cancels an appointment in OpenEMR, the SIU message flows outbound from OpenEMR through OIE CH-G channel to eCW's MLLP listener.

**Reference Spec**: `interface/orders/gen_hl7_siu.inc.php` (HL7 SIU message format)

### Supported Message Types

| Event Type | OpenEMR Trigger | eCW Action |
|------------|-----------------|------------|
| `SIU^S12` | Appointment created in OpenEMR | Create new appointment in eCW |
| `SIU^S13` | Appointment rescheduled in OpenEMR | Update existing appointment in eCW |
| `SIU^S15` | Appointment cancelled/deleted in OpenEMR | Cancel appointment in eCW |

---

## Prerequisites

### 1. SIU Push Must Be Enabled (Mandatory)

The SIU push feature is controlled by globals in **Admin > Globals > Connectors**:

| Global | Description | Required Value |
|--------|-------------|----------------|
| `siu_push_enabled` | Master toggle for SIU push | `1` (enabled) |
| `siu_push_provider_id` | Procedure provider ID for the SIU MLLP endpoint | Valid ppid (e.g., `11`) |
| `siu_push_template_id` | Optional: specific template ID (blank = use default) | `''` (blank for default) |

### 2. Procedure Provider Must Be Configured (Mandatory)

A procedure provider record must exist pointing to the OIE CH-G channel's MLLP listener port:

```sql
SELECT ppid, name, protocol, remote_host, send_app_id, send_fac_id, recv_app_id, recv_fac_id, DorP
FROM procedure_providers WHERE ppid = 11;
```

| Field | Value | Description |
|-------|-------|-------------|
| `name` | `eCW SIU Outbound` | Descriptive name |
| `protocol` | `MLLP` | Transport protocol |
| `remote_host` | `host.docker.internal:10007` | OIE CH-G listener (Docker) |
| `send_app_id` | `OPENEMR` | MSH-3: Sending Application |
| `send_fac_id` | `DE_FACILITY` | MSH-4: Sending Facility |
| `recv_app_id` | `ECW` | MSH-5: Receiving Application |
| `recv_fac_id` | (empty) | MSH-6: Receiving Facility |
| `DorP` | `T` | MSH-11: Processing ID (`T`=Testing, `P`=Production) |
| `active` | `1` | Provider is active |

### 3. HL7 Message Templates Must Exist (Mandatory)

Three default templates must be active in `hl7_message_templates`:

| ID | Template Name | Message Type | Default | Active |
|----|---------------|--------------|---------|--------|
| 3 | Default SIU^S12 (eCW-compatible) | `SIU^S12` | 1 | 1 |
| 7 | eCW SIU Reschedule | `SIU^S13` | 1 | 1 |
| 8 | eCW SIU Cancel | `SIU^S15` | 1 | 1 |

### 4. OIE CH-G Channel Must Be Deployed

The CH-G channel in OIE must be imported, deployed, and STARTED before messages can flow.

### 5. ADT Sync Should Be Active (Recommended)

For eCW to accept SIU messages, the patient should already exist in eCW's system. Ensure the ADT push channel (CH-F) has synced patient demographics to eCW before sending appointment data.

### Summary of Prerequisites

| Prerequisite | Required? | What happens if missing |
|---|---|---|
| `siu_push_enabled = 1` | **Yes** | Events silently ignored, no SIU messages sent |
| Procedure provider ppid configured | **Yes** | Events silently ignored |
| HL7 templates in database | **Yes** | Falls back to hardcoded message format |
| OIE CH-G deployed and STARTED | **Yes** | MLLP connection refused, error logged |
| ADT sync completed before SIU | Recommended | eCW may reject appointment for unknown patient |

---

## Data Flow

### Architecture

```
OpenEMR (Docker)                OIE (Docker)                   eCW / Test Receiver
+------------------+            +------------------+           +------------------+
|  Calendar UI /   |   MLLP    |  CH-G Channel    |   MLLP   |  eCW MLLP        |
|  REST API /      |---------->|  Source: :10007   |---------->|  Listener        |
|  FHIR API        |           |  Dest: eCW:10007 |           |  (port 10007)    |
|                  |<----------|  ACK relay        |<----------|  ACK Response    |
+------------------+            +------------------+           +------------------+

  Procedure Provider              OIE Docker Port               Production:
  remote_host:                    Mapping:                      10.7.106.3:10007
  host.docker.internal:10007     10007:10007                   Local Dev:
                                                               host.docker.internal:10017
```

### Step-by-Step Flow

1. **User creates, reschedules, or cancels an appointment** in OpenEMR (via Calendar UI, REST API, or FHIR API)
2. **OpenEMR dispatches event**: `AppointmentCreatedEvent`, `AppointmentUpdatedEvent`, or `AppointmentDeletedEvent`
3. **SIU push listener** catches the event (`siu_push_on_appointment_created/updated/deleted`)
4. **Guard checks** run: Is SIU push enabled? Is a provider configured? Is the eid valid? Is this a re-push from an inbound SIU? (loop prevention)
5. **`gen_hl7_siu()`** loads appointment + patient + provider + facility data from DB (or uses pre-deletion data for S15)
6. **Template engine** loads the matching template from `hl7_message_templates` and resolves placeholders
7. **`send_hl7_order()`** transmits the HL7 message via MLLP TCP to the procedure provider endpoint (`host.docker.internal:10007`)
8. **OIE CH-G channel** receives the message on its TCP Listener (port 10007)
9. **Source transformer** logs all segments with `[CH-G]` prefix
10. **Destination connector** forwards the raw HL7 via MLLP to eCW (production: `10.7.106.3:10007`, local dev: `host.docker.internal:10017`)
11. **eCW** processes the appointment and returns an ACK
12. **OIE postprocessor** relays the ACK back to OpenEMR
13. **OpenEMR** receives the ACK and logs success via `EventAuditLogger`

### Detailed Code Flow

```
User creates/updates/deletes appointment in OpenEMR
  |
  v
Event Dispatched (via AppointmentService or add_edit_event.php)
  |-- AppointmentCreatedEvent  → siu_push_on_appointment_created()
  |-- AppointmentUpdatedEvent  → siu_push_on_appointment_updated()
  |-- AppointmentDeletedEvent  → siu_push_on_appointment_deleted()
  |
  v
SIU Push Listener                            [library/siu_push_listener.php]
  |-- Guard: siu_push_enabled?               [line 31]
  |-- Guard: _siu_receiving_in_progress?     [line 36] (loop prevention)
  |-- Guard: siu_push_provider_id > 0?       [line 41]
  |-- Guard: eid > 0?                        [line 47]
  |
  v
HL7 Message Generation
  |-- S12/S13: gen_hl7_siu($eid, $ppid, $event_type, &$out)
  |     |-- Loads data via JOIN query         [gen_hl7_siu.inc.php:38-54]
  |     |-- Calls gen_hl7_siu_from_data()
  |
  |-- S15: gen_hl7_siu_from_data($appointmentData, $ppid, 'S15', &$out)
  |     |-- Uses pre-deletion data from event [siu_push_listener.php:244]
  |     |-- Maps field aliases (patient_street→street, pce_aid_npi→provider_npi, etc.)
  |
  v
gen_hl7_siu_from_data()                     [gen_hl7_siu.inc.php:74]
  |-- load_hl7_template('SIU^S12/S13/S15')  [hl7_template_engine.inc.php:374]
  |-- build_siu_placeholders()               [hl7_template_engine.inc.php:517]
  |-- resolve_hl7_template()                 [hl7_template_engine.inc.php:357]
  |-- If no template: hardcoded fallback     [gen_hl7_siu.inc.php:100-214]
  |
  v
send_hl7_order($ppid, $hl7_out, 'siu_appt_push')  [gen_hl7_order.inc.php]
  |-- MLLP TCP connection to procedure provider endpoint
  |-- Sends: 0x0B + HL7 message + 0x1C0D (MLLP framing)
  |-- Receives ACK
  |
  v
OIE CH-G Channel (port 10007)
  |-- Source transformer: logs [CH-G] segments
  |-- Destination: MLLP TCP to eCW
  |-- Postprocessor: relays ACK back
  |
  v
eCW receives SIU^S12/S13/S15 → processes appointment → returns ACK
```

---

## HL7 Message Format

The SIU message format is identical for all three event types. Only `MSH-9` changes to reflect the event code (`S12`, `S13`, or `S15`). All messages contain 6 segments: MSH, SCH, PID, PV1, AIG, AIL.

### Template Format

All three templates use the same structure with placeholders:

```
MSH|^~\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||SIU^{event.type}|{sys.msgid}|{pp.DorP}|2.3
SCH|{appointment.eid}||||||{appointment.reason}|{appointment.category_id}^{appointment.category_name}|{appointment.duration}^min|min|^^{appointment.duration}^{appointment.start_datetime}^{appointment.end_datetime}|{provider.npi}^{provider.lname}^{provider.fname}||||{provider.npi}^{provider.lname}^{provider.fname}|||||||||{appointment.status}
PID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}
PV1|1|O
AIG|1||{provider.npi}^{provider.lname}^{provider.fname}
AIL|1||{facility.name}
```

### Complete Message Examples

#### SIU^S12 — New Appointment

```
MSH|^~\&|OPENEMR|DE_FACILITY|ECW||20260617130221||SIU^S12|SIU00000042130221|T|2.3
SCH|42||||||Office Visit|5^Office Visit|15^min|min|^^15^20260617140000^20260617141500|0000000000^Urgent Care^Provider||||0000000000^Urgent Care^Provider|||||||||-
PID|1|1|1||Khan^Abraham^||19021106|M|||123 High Way^^Westboro^MA^01581||(508)508-5085|
PV1|1|O
AIG|1||0000000000^Urgent Care^Provider
AIL|1||Doctors Express
```

#### SIU^S13 — Rescheduled Appointment

```
MSH|^~\&|OPENEMR|DE_FACILITY|ECW||20260617130538||SIU^S13|SIU00000042130538|T|2.3
SCH|42||||||Follow-up - RESCHEDULED|5^Office Visit|30^min|min|^^30^20260617153000^20260617160000|0000000000^Urgent Care^Provider||||0000000000^Urgent Care^Provider|||||||||-
PID|1|1|1||Khan^Abraham^||19021106|M|||123 High Way^^Westboro^MA^01581||(508)508-5085|
PV1|1|O
AIG|1||0000000000^Urgent Care^Provider
AIL|1||Doctors Express
```

#### SIU^S15 — Cancelled Appointment

```
MSH|^~\&|OPENEMR|DE_FACILITY|ECW||20260617130543||SIU^S15|SIU00000042130543|T|2.3
SCH|42||||||Follow-up - RESCHEDULED|5^Office Visit|30^min|min|^^30^20260617153000^20260617160000|0000000000^Urgent Care^Provider||||0000000000^Urgent Care^Provider|||||||||-
PID|1|1|1||Khan^Abraham^||19021106|M|||123 High Way^^Westboro^MA^01581||(508)508-5085|
PV1|1|O
AIG|1||0000000000^Urgent Care^Provider
AIL|1||Doctors Express
```

---

## Segment-by-Segment Specification

### MSH — Message Header

```
MSH|^~\&|<send_app>|<send_fac>|<recv_app>|<recv_fac>|<timestamp>||SIU^<event>|<ctrl_id>|<proc_id>|2.3
```

| Field | Position | Required | Description | Source | Example |
|-------|----------|----------|-------------|--------|---------|
| Encoding Characters | MSH-2 | R | Always `^~\&` | Static | `^~\&` |
| Sending Application | MSH-3 | R | OpenEMR application ID | `procedure_providers.send_app_id` | `OPENEMR` |
| Sending Facility | MSH-4 | R | OpenEMR facility ID | `procedure_providers.send_fac_id` | `DE_FACILITY` |
| Receiving Application | MSH-5 | R | eCW application ID | `procedure_providers.recv_app_id` | `ECW` |
| Receiving Facility | MSH-6 | O | eCW facility ID | `procedure_providers.recv_fac_id` | (empty) |
| Date/Time | MSH-7 | R | Message timestamp (YYYYMMDDHHmmss) | `date('YmdHis')` | `20260617130221` |
| Security | MSH-8 | O | API key value (often empty) | `procedure_providers.api_key_value` | (empty) |
| Message Type | MSH-9 | R | `SIU^S12` or `SIU^S13` or `SIU^S15` | Event type | `SIU^S12` |
| Message Control ID | MSH-10 | R | Unique ID: `SIU` + zero-padded eid + HHmmss | Generated | `SIU00000042130221` |
| Processing ID | MSH-11 | R | `T` (Testing) or `P` (Production) | `procedure_providers.DorP` | `T` |
| Version ID | MSH-12 | R | HL7 version | Static | `2.3` |

### SCH — Scheduling Activity Information (25 fields)

```
SCH|<eid>||||||<reason>|<catid>^<category>|<duration>^min|min|^^<duration>^<start>^<end>|<npi>^<lname>^<fname>||||<npi>^<lname>^<fname>||||||||<status>
```

| Field | Position | Required | Description | Source | Example |
|-------|----------|----------|-------------|--------|---------|
| Placer Appointment ID | SCH-1 | R | OpenEMR appointment EID | `pc_eid` | `42` |
| Filler Appointment ID | SCH-2 | N | Empty | — | |
| Occurrence Number | SCH-3 | N | Empty | — | |
| Placer Group Number | SCH-4 | N | Empty | — | |
| Schedule ID | SCH-5 | N | Empty | — | |
| Event Reason | SCH-6 | N | Empty | — | |
| Appointment Reason | SCH-7 | R | Reason/comment text | `pc_hometext` | `Office Visit` |
| Appointment Type | SCH-8 | R | `catid^category_name` | `pc_catid`, `pc_catname` | `5^Office Visit` |
| Appointment Duration | SCH-9 | R | `minutes^min` | `pc_duration / 60` | `15^min` |
| Duration Units | SCH-10 | R | Always `min` | Static | `min` |
| Timing Quantity | SCH-11 | R | `^^duration^start_dt^end_dt` | Computed from `pc_eventDate`, `pc_startTime`, `pc_endTime` | `^^15^20260617140000^20260617141500` |
| Placer Contact Person | SCH-12 | R | `NPI^LastName^FirstName` | `users` table via `pc_aid` | `0000000000^Urgent Care^Provider` |
| Placer Contact Phone | SCH-13 | N | Empty | — | |
| Placer Contact Address | SCH-14 | N | Empty | — | |
| Placer Contact Location | SCH-15 | N | Empty | — | |
| Filler Contact Person | SCH-16 | R | `NPI^LastName^FirstName` (same as SCH-12) | Same as SCH-12 | `0000000000^Urgent Care^Provider` |
| SCH-17 through SCH-24 | — | N | Empty (8 fields) | — | |
| Filler Status Code | SCH-25 | R | Appointment status | `pc_apptstatus` | `-` (pending), `x` (cancelled) |

### PID — Patient Identification (14 fields)

```
PID|1|<pubpid>|<pid>||<lname>^<fname>^<mname>||<DOB>|<sex>|||<street>^^<city>^<state>^<zip>||<phone_home>|<phone_biz>
```

| Field | Position | Required | Description | Source | Example |
|-------|----------|----------|-------------|--------|---------|
| Set ID | PID-1 | R | Always `1` | Static | `1` |
| External Patient ID | PID-2 | **R** | **Public Patient ID (eCW Account Number)** | `patient_data.pubpid` | `1` |
| Internal Patient ID | PID-3 | R | OpenEMR internal PID | `patient_data.pid` | `1` |
| Alternate Patient ID | PID-4 | N | Empty | — | |
| Patient Name | PID-5 | **R** | `LastName^FirstName^MiddleName` | `patient_data` | `Khan^Abraham^` |
| Mother's Maiden Name | PID-6 | N | Empty | — | |
| Date of Birth | PID-7 | **R** | `YYYYMMDD` | `patient_data.DOB` | `19021106` |
| Sex | PID-8 | **R** | `M`, `F`, or `U` | `patient_data.sex` (via `hl7Sex()`) | `M` |
| Patient Alias | PID-9 | N | Empty | — | |
| Race | PID-10 | N | Empty | — | |
| Patient Address | PID-11 | O | `Street^^City^State^ZIP` | `patient_data` | `123 High Way^^Westboro^MA^01581` |
| County Code | PID-12 | N | Empty | — | |
| Phone Home | PID-13 | O | Phone number (formatted) | `patient_data.phone_home` | `(508)508-5085` |
| Phone Business | PID-14 | O | Phone number (formatted) | `patient_data.phone_biz` | |

**Note:** PID-2 uses `pubpid` (External ID) as the primary patient identifier for eCW cross-referencing. This matches the eCW Account Number populated during ADT sync.

### PV1 — Patient Visit

```
PV1|1|O
```

| Field | Position | Description | Example |
|-------|----------|-------------|---------|
| Set ID | PV1-1 | Always `1` | `1` |
| Patient Class | PV1-2 | `O` = Outpatient | `O` |

### AIG — General Resource (Provider)

```
AIG|1||<npi>^<lname>^<fname>
```

| Field | Position | Description | Source | Example |
|-------|----------|-------------|--------|---------|
| Set ID | AIG-1 | Always `1` | Static | `1` |
| Segment Action Code | AIG-2 | Empty | — | |
| Resource ID | AIG-3 | `NPI^LastName^FirstName` | `users` table via `pc_aid` | `0000000000^Urgent Care^Provider` |

### AIL — Location Resource (Facility)

```
AIL|1||<facility_name>
```

| Field | Position | Description | Source | Example |
|-------|----------|-------------|--------|---------|
| Set ID | AIL-1 | Always `1` | Static | `1` |
| Segment Action Code | AIL-2 | Empty | — | |
| Location Resource ID | AIL-3 | Facility name | `facility.name` | `Doctors Express` |

---

## Loop Prevention

When OpenEMR receives an inbound SIU from eCW (via CH-K) and creates/updates an appointment, a global flag prevents the SIU push listener from re-sending that appointment change back to eCW:

```php
// Set by receive_hl7_siu() in mllp_inbound_handlers.inc.php
$GLOBALS['_siu_receiving_in_progress'] = true;

// Checked by all SIU push listeners
if (!empty($GLOBALS['_siu_receiving_in_progress'])) {
    return; // Skip push — this appointment came from an inbound SIU
}
```

This prevents the infinite loop: `eCW → OpenEMR → eCW → OpenEMR → ...`

The flag is cleared in the `finally` block of `receive_hl7_siu()` after processing completes.

---

## Event Handling Details

### SIU^S12 — New Appointment

**Trigger:** `AppointmentCreatedEvent` dispatched by `AppointmentService::insert()` or `add_edit_event.php`

**Listener:** `siu_push_on_appointment_created()` at `siu_push_listener.php:28`

**Data source:** `gen_hl7_siu($eid, $ppid, 'S12', &$out)` — loads data from DB via JOIN query

**Flow:**
1. Appointment created in `openemr_postcalendar_events`
2. Event dispatched with `eid`, `pid`, and appointment data
3. Listener generates SIU^S12 from current DB state
4. Message sent via MLLP to procedure provider endpoint
5. Audit log: `siu_appt_push` — "SIU^S12 sent"

### SIU^S13 — Rescheduled Appointment

**Trigger:** `AppointmentUpdatedEvent` dispatched by `AppointmentService::update()` or `add_edit_event.php`

**Listener:** `siu_push_on_appointment_updated()` at `siu_push_listener.php:117`

**Data source:** `gen_hl7_siu($eid, $ppid, 'S13', &$out)` — loads data from DB via JOIN query (gets UPDATED values)

**Flow:**
1. Appointment updated in `openemr_postcalendar_events`
2. Event dispatched with `eid`, before-data, and after-data
3. Listener generates SIU^S13 from current DB state (post-update)
4. Message sent via MLLP
5. Audit log: `siu_appt_push` — "SIU^S13 sent"

### SIU^S15 — Cancelled Appointment

**Trigger:** `AppointmentDeletedEvent` dispatched by `AppointmentService::deleteAppointmentRecord()` or `add_edit_event.php`

**Listener:** `siu_push_on_appointment_deleted()` at `siu_push_listener.php:207`

**Data source:** `gen_hl7_siu_from_data($appointmentData, $ppid, 'S15', &$out)` — uses **pre-deletion data** from the event (the DB record may be deleted by the time the listener runs)

**Field alias mapping** (getAppointment() field names → gen_hl7_siu_from_data() expected names):

| getAppointment() field | Mapped to | Used in |
|------------------------|-----------|---------|
| `patient_street` | `street` | PID-11 |
| `patient_city` | `city` | PID-11 |
| `patient_state` | `state` | PID-11 |
| `patient_postal_code` | `postal_code` | PID-11 |
| `pce_aid_npi` | `provider_npi` | SCH-12, SCH-16, AIG-3 |

**Flow:**
1. Appointment data captured BEFORE deletion/cancellation
2. Appointment status set to `x` (cancelled) or record deleted
3. Event dispatched with `eid` and pre-deletion data
4. Listener maps field aliases and generates SIU^S15
5. Message sent via MLLP
6. Audit log: `siu_appt_push` — "SIU^S15 sent"

---

## Template Engine

### How Templates Are Resolved

1. `gen_hl7_siu_from_data()` calls `load_hl7_template('SIU^S12', $template_id)`
2. `load_hl7_template()` queries `hl7_message_templates` for the matching `message_type` with `is_default = 1` and `active = 1`
3. If a template is found, `build_siu_placeholders()` builds the token map from appointment, patient, provider, and facility data
4. `resolve_hl7_template()` replaces all `{placeholder}` tokens with resolved values
5. Line endings normalized: `\n` → `\r` (HL7 segment terminator)

### Available SIU Placeholders

| Placeholder | Description | Example Value |
|-------------|-------------|---------------|
| `{patient.pid}` | Internal Patient ID | `1` |
| `{patient.pubpid}` | Public Patient ID (eCW Account Number) | `1` |
| `{patient.fname}` | First Name | `Abraham` |
| `{patient.lname}` | Last Name | `Khan` |
| `{patient.mname}` | Middle Name | |
| `{patient.dob}` | Date of Birth (YYYYMMDD) | `19021106` |
| `{patient.sex}` | Sex (M/F/U) | `M` |
| `{patient.street}` | Street Address | `123 High Way` |
| `{patient.city}` | City | `Westboro` |
| `{patient.state}` | State | `MA` |
| `{patient.zip}` | Postal Code | `01581` |
| `{patient.phone_home}` | Home Phone (formatted) | `(508)508-5085` |
| `{patient.phone_biz}` | Business Phone (formatted) | |
| `{provider.npi}` | Provider NPI | `0000000000` |
| `{provider.fname}` | Provider First Name | `Provider` |
| `{provider.lname}` | Provider Last Name | `Urgent Care` |
| `{event.type}` | SIU Event Code | `S12`, `S13`, `S15` |
| `{appointment.eid}` | Appointment Event ID | `42` |
| `{appointment.reason}` | Appointment Reason (pc_hometext) | `Office Visit` |
| `{appointment.category_id}` | Category ID | `5` |
| `{appointment.category_name}` | Category Name | `Office Visit` |
| `{appointment.duration}` | Duration (minutes) | `15` |
| `{appointment.start_datetime}` | Start DateTime (YYYYMMDDHHmmss) | `20260617140000` |
| `{appointment.end_datetime}` | End DateTime (YYYYMMDDHHmmss) | `20260617141500` |
| `{appointment.status}` | Appointment Status Code | `-` |
| `{facility.name}` | Facility Name | `Doctors Express` |
| `{pp.send_app_id}` | MSH-3: Sending Application | `OPENEMR` |
| `{pp.send_fac_id}` | MSH-4: Sending Facility | `DE_FACILITY` |
| `{pp.recv_app_id}` | MSH-5: Receiving Application | `ECW` |
| `{pp.recv_fac_id}` | MSH-6: Receiving Facility | |
| `{pp.DorP}` | MSH-11: Processing ID | `T` |
| `{sys.timestamp}` | Current Timestamp (YYYYMMDDHHmmss) | `20260617130221` |
| `{sys.msgid}` | Message Control ID | `SIU00000042130221` |

---

## OIE Channel Configuration

### CH-G: SIU Inbound to eCW

**File**: `oie/channels/CH-G_MLLP_SIU_Appt_OpenEMR_Receiver.xml`

| Property | Value |
|----------|-------|
| Channel ID | `ch-g-mllp-siu-appt-openemr` |
| Channel Name | `CH-G_MLLP_SIU_Appt_OpenEMR_Receiver` |
| Source | TCP Listener (MLLP) on port **10007** |
| Destination | TCP Sender (MLLP) — see below |
| Data Type | Raw (forwards HL7 as-is) |
| Template | `${rawHL7}` (no transformation) |
| Response Variable | `Postprocessor` |
| Processing Threads | 5 |
| Max Connections | 10 |
| Charset | UTF-8 |

**Destination (Production):**

| Property | Value |
|----------|-------|
| Remote Address | `10.7.106.3` |
| Remote Port | `10007` |
| Description | eCW Live MLLP listener |

**Destination (Local Dev):**

| Property | Value |
|----------|-------|
| Remote Address | `host.docker.internal` |
| Remote Port | `10017` |
| Description | Test receiver script |

**Source transformer** logs:
- `[CH-G][SIU]` — message type banner (NEW/RESCHEDULE/CANCEL)
- `[CH-G][MSH]` — message type, control ID, sending/receiving apps
- `[CH-G][SCH]` — appointment ID, reason, timing, provider
- `[CH-G][PID]` — patient name, pubpid, DOB, sex
- `[CH-G][AIG]` — provider NPI and name
- `[CH-G][AIL]` — facility/location name

**Postprocessor** builds an HL7 ACK from the destination response and puts it in `responseMap('Postprocessor')` for relay back to OpenEMR.

### Docker Port Mapping

Port 10007 is mapped in `docker-compose.yml`:

```yaml
ports:
  - "10007:10007"  # CH-G: OpenEMR SIU outbound to eCW (SIU^S12/S13/S15)
```

### Import and Deploy

```bash
# Import CH-G channel
curl -k -X POST "https://localhost:8443/api/channels" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: OpenAPI" \
  -u admin:admin \
  -d @oie/channels/CH-G_MLLP_SIU_Appt_OpenEMR_Receiver.xml

# Deploy the channel
curl -k -X POST "https://localhost:8443/api/channels/ch-g-mllp-siu-appt-openemr/_deploy" \
  -H "X-Requested-With: OpenAPI" \
  -u admin:admin

# Verify status
curl -k -s "https://localhost:8443/api/channels/statuses" \
  -H "X-Requested-With: XMLHttpRequest" \
  -u admin:admin
```

---

## Files Modified/Created

### OpenEMR Core Files (Already Existing)

| File | Description |
|------|-------------|
| `library/siu_push_listener.php` | Event listener callbacks for S12/S13/S15 push |
| `interface/orders/gen_hl7_siu.inc.php` | SIU HL7 message generator (template + hardcoded fallback) |
| `library/hl7_template_engine.inc.php` | Template engine with `build_siu_placeholders()` |
| `src/Events/Appointments/AppointmentCreatedEvent.php` | Event class: `(int $eid, int $pid, array $data)` |
| `src/Events/Appointments/AppointmentUpdatedEvent.php` | Event class: `(int $eid, array $beforeData, array $afterData)` |
| `src/Events/Appointments/AppointmentDeletedEvent.php` | Event class: `(int $eid, array $appointmentData)` |
| `src/Services/AppointmentService.php` | Registers SIU listeners in constructor (lines 60-77) |
| `interface/main/calendar/add_edit_event.php` | Calendar UI — dispatches appointment events |
| `library/globals.inc.php` | Defines `siu_push_enabled`, `siu_push_provider_id`, `siu_push_template_id` globals |

### OIE Channel

| File | Location | Description |
|------|----------|-------------|
| `CH-G_MLLP_SIU_Appt_OpenEMR_Receiver.xml` | `oie/channels/` (in healthcare_setup) | OIE channel: receives SIU from OpenEMR on port 10007, forwards to eCW |

### Test Files

| File | Description |
|------|-------------|
| `docker/development-easy/test_ecw_siu_receiver.py` | **NEW** — Mock eCW SIU receiver (MLLP listener on port 10017) |

---

## Testing

### Test Receiver Script

**File**: `docker/development-easy/test_ecw_siu_receiver.py`

A Python MLLP listener that simulates eCW's SIU inbound interface. Parses and displays all SIU segments with formatted output.

```bash
# Start receiver on default port 10017:
python3 docker/development-easy/test_ecw_siu_receiver.py

# Custom port:
python3 docker/development-easy/test_ecw_siu_receiver.py --port 10017

# Simulate error ACK:
python3 docker/development-easy/test_ecw_siu_receiver.py --ack-code AE
```

| Argument | Default | Description |
|----------|---------|-------------|
| `--host` | `0.0.0.0` | Bind address |
| `--port` | `10017` | Listen port |
| `--ack-code` | `AA` | ACK response code (`AA`/`AE`/`AR`) |

The receiver parses and displays:
- **MSH**: message type, control ID, sending/receiving app/fac, timestamp, HL7 version
- **SCH**: appointment ID, category, duration, timing, provider, reason, status
- **PID**: pubpid, internal pid, name, DOB, sex, address, phones
- **PV1**: patient class
- **AIG**: provider NPI and name
- **AIL**: facility name

### CLI Test Script

For programmatic testing without the OpenEMR UI, use `/tmp/test_siu_push.php` inside the OpenEMR container:

```bash
# Copy to container:
docker cp /tmp/test_siu_push.php development-easy-openemr-1:/tmp/

# Test S12 (creates a new appointment and dispatches event):
docker exec development-easy-openemr-1 php /tmp/test_siu_push.php S12

# Test S13 (reschedules the last appointment):
docker exec development-easy-openemr-1 php /tmp/test_siu_push.php S13

# Test S15 (cancels the last appointment):
docker exec development-easy-openemr-1 php /tmp/test_siu_push.php S15

# Test with specific appointment eid:
docker exec development-easy-openemr-1 php /tmp/test_siu_push.php S13 42
```

### End-to-End Test Procedure

1. **Start the test receiver:**
   ```bash
   python3 docker/development-easy/test_ecw_siu_receiver.py --port 10017
   ```

2. **Verify CH-G is deployed and STARTED in OIE:**
   ```bash
   curl -sk 'https://localhost:8443/api/channels/statuses' \
     -u 'admin:admin' -H 'X-Requested-With: XMLHttpRequest' | \
     python3 -c "import sys,json; [print(f\"{c['name']}: {c['state']}\") for c in json.load(sys.stdin) if 'CH-G' in c.get('name','')]"
   ```

3. **Create appointment in OpenEMR** (Calendar UI or CLI test script) → verify SIU^S12 arrives at test receiver

4. **Reschedule appointment** → verify SIU^S13 arrives with updated data (new time, duration)

5. **Cancel appointment** → verify SIU^S15 arrives

6. **Check OIE logs:**
   ```bash
   docker logs oie 2>&1 | grep "\[CH-G\]" | tail -30
   ```

7. **Check OpenEMR audit log:**
   ```sql
   SELECT date, event, comments FROM log
   WHERE event = 'siu_appt_push'
   ORDER BY date DESC LIMIT 10;
   ```

### End-to-End Test Results

All three event types tested successfully on local dev (June 17, 2026):

```
# Message #1 — S12 (New Appointment)
  Message Type     : SIU^S12
  Appointment ID   : 42
  Duration         : 15^min
  Start            : 20260617140000
  End              : 20260617141500
  Patient          : Khan, Abraham (PubPID: 1)
  Provider         : Provider Urgent Care (NPI: 0000000000)
  Facility         : Doctors Express
  ACK              : AA ✓

# Message #2 — S13 (Rescheduled Appointment)
  Message Type     : SIU^S13
  Appointment ID   : 42
  Duration         : 30^min  (changed from 15)
  Start            : 20260617153000  (changed from 140000)
  End              : 20260617160000  (changed from 141500)
  Reason           : SIU Push Test - RESCHEDULED via script
  ACK              : AA ✓

# Message #3 — S15 (Cancelled Appointment)
  Message Type     : SIU^S15
  Appointment ID   : 42
  ACK              : AA ✓
```

### Verification Checklist

| Test | Expected Result |
|------|----------------|
| S12 appointment create → SIU^S12 sent | Message arrives at receiver with all 6 segments |
| S13 appointment reschedule → SIU^S13 sent | Message shows updated time/duration/reason |
| S15 appointment cancel → SIU^S15 sent | Message type is SIU^S15 |
| PID-2 contains pubpid (not pid) | External patient ID used for eCW cross-reference |
| SCH has 25 fields | All field positions correct |
| PID has 14 fields | All field positions correct |
| Provider in SCH-12, SCH-16, AIG-3 match | Same NPI^Last^First in all three |
| AIL-3 contains facility name | Facility from appointment record |
| ACK received and logged | Audit log shows `siu_appt_push` events |
| Inbound SIU does NOT trigger re-push | Loop prevention flag works |
| OIE logs show `[CH-G]` entries | Source transformer logging works |
| `siu_push_enabled = 0` suppresses push | No messages sent when disabled |

---

## Database Setup

### Create Procedure Provider

```sql
INSERT INTO procedure_providers SET
  name = 'eCW SIU Outbound',
  protocol = 'MLLP',
  remote_host = 'host.docker.internal:10007',
  send_app_id = 'OPENEMR',
  send_fac_id = 'DE_FACILITY',
  recv_app_id = 'ECW',
  recv_fac_id = '',
  DorP = 'T',
  direction = 'B',
  active = 1;
-- Note the ppid returned (e.g., 11)
```

### Create HL7 Templates

```sql
-- SIU^S12 (New Appointment) — may already exist as id=3
INSERT INTO hl7_message_templates (template_name, message_type, template_body, is_default, active)
VALUES ('Default SIU^S12 (eCW-compatible)', 'SIU^S12',
'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||SIU^{event.type}|{sys.msgid}|{pp.DorP}|2.3\rSCH|{appointment.eid}||||||{appointment.reason}|{appointment.category_id}^{appointment.category_name}|{appointment.duration}^min|min|^^{appointment.duration}^{appointment.start_datetime}^{appointment.end_datetime}|{provider.npi}^{provider.lname}^{provider.fname}||||{provider.npi}^{provider.lname}^{provider.fname}|||||||||{appointment.status}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}\rPV1|1|O\rAIG|1||{provider.npi}^{provider.lname}^{provider.fname}\rAIL|1||{facility.name}',
1, 1);

-- SIU^S13 (Reschedule)
INSERT INTO hl7_message_templates (template_name, message_type, template_body, is_default, active)
VALUES ('eCW SIU Reschedule', 'SIU^S13',
'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||SIU^{event.type}|{sys.msgid}|{pp.DorP}|2.3\rSCH|{appointment.eid}||||||{appointment.reason}|{appointment.category_id}^{appointment.category_name}|{appointment.duration}^min|min|^^{appointment.duration}^{appointment.start_datetime}^{appointment.end_datetime}|{provider.npi}^{provider.lname}^{provider.fname}||||{provider.npi}^{provider.lname}^{provider.fname}|||||||||{appointment.status}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}\rPV1|1|O\rAIG|1||{provider.npi}^{provider.lname}^{provider.fname}\rAIL|1||{facility.name}',
1, 1);

-- SIU^S15 (Cancel)
INSERT INTO hl7_message_templates (template_name, message_type, template_body, is_default, active)
VALUES ('eCW SIU Cancel', 'SIU^S15',
'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||SIU^{event.type}|{sys.msgid}|{pp.DorP}|2.3\rSCH|{appointment.eid}||||||{appointment.reason}|{appointment.category_id}^{appointment.category_name}|{appointment.duration}^min|min|^^{appointment.duration}^{appointment.start_datetime}^{appointment.end_datetime}|{provider.npi}^{provider.lname}^{provider.fname}||||{provider.npi}^{provider.lname}^{provider.fname}|||||||||{appointment.status}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}\rPV1|1|O\rAIG|1||{provider.npi}^{provider.lname}^{provider.fname}\rAIL|1||{facility.name}',
1, 1);
```

**Important:** Template bodies use `\r` (carriage return, 0x0D) as the HL7 segment terminator between segments. When inserting via SQL, use the literal `\r` escape.

### Enable Globals

```sql
-- Enable SIU push
UPDATE globals SET gl_value = '1' WHERE gl_name = 'siu_push_enabled';

-- Set the procedure provider ID (use the ppid from the INSERT above)
UPDATE globals SET gl_value = '11' WHERE gl_name = 'siu_push_provider_id';

-- Leave template ID blank to use default templates per message type
UPDATE globals SET gl_value = '' WHERE gl_name = 'siu_push_template_id';
```

---

## Troubleshooting

### No SIU message sent when appointment is created/updated/deleted

1. **Check globals are enabled:**
   ```sql
   SELECT gl_name, gl_value FROM globals WHERE gl_name IN ('siu_push_enabled', 'siu_push_provider_id');
   ```
   - `siu_push_enabled` must be `1`
   - `siu_push_provider_id` must be a valid ppid > 0

2. **Check procedure provider exists and is active:**
   ```sql
   SELECT ppid, name, protocol, remote_host, active FROM procedure_providers WHERE ppid = 11;
   ```

3. **Check if loop prevention is blocking:** If the appointment was created by an inbound SIU (from eCW via CH-K), the `_siu_receiving_in_progress` flag suppresses re-push. This is intentional.

### MLLP connection refused

- **Check OIE is running:** `docker ps | grep oie`
- **Check CH-G is deployed and STARTED:** Use OIE web GUI at `https://localhost:8443`
- **Check port mapping:** `docker port oie 10007` should show `0.0.0.0:10007`
- **Test port connectivity:** `nc -z localhost 10007`

### Message sent but not arriving at eCW / test receiver

1. **Check OIE logs for errors:**
   ```bash
   docker logs oie 2>&1 | grep "\[CH-G\]" | tail -30
   ```

2. **Check CH-G destination configuration:** The destination host/port must match where eCW (or test receiver) is listening:
   - Production: `10.7.106.3:10007`
   - Local dev: `host.docker.internal:10017`

3. **Check test receiver is running:** `lsof -i :10017`

### Template not found — using hardcoded fallback

```sql
SELECT id, template_name, message_type, is_default, active
FROM hl7_message_templates
WHERE message_type LIKE 'SIU%';
```

All three templates (S12, S13, S15) must have `is_default = 1` and `active = 1`.

### S15 (cancel) message has missing fields

The S15 handler uses pre-deletion data from `AppointmentService::getAppointment()`. Some fields require alias mapping. Check `siu_push_listener.php:247-258` for the field map.

If `provider_npi` is empty in the S15 message, verify the alias mapping for `pce_aid_npi` → `provider_npi`.

### Audit log verification

```sql
SELECT date, event, user, success, comments
FROM log
WHERE event = 'siu_appt_push'
ORDER BY date DESC LIMIT 10;
```

---

## Live Deployment Guide

### Part A: OIE Channel Setup

1. **Update CH-G destination** to point to eCW's live MLLP listener:
   - `<remoteAddress>`: `10.7.106.3`
   - `<remotePort>`: `10007`
   - Update deploy script log messages to reflect production host

2. **Import CH-G** via OIE REST API or web GUI

3. **Deploy and start** the channel

### Part B: OpenEMR Database Setup

1. **Create procedure provider** (ppid) pointing to OIE CH-G:
   - `remote_host`: `host.docker.internal:10007` (Docker) or `oie:10007` (same Docker network)
   - `DorP`: Change to `P` for production

2. **Create/verify HL7 templates** (S12, S13, S15) — see Database Setup section

3. **Enable globals:**
   - `siu_push_enabled` = `1`
   - `siu_push_provider_id` = the ppid from step 1

### Part C: Verification

1. Create a test appointment in OpenEMR
2. Verify SIU^S12 appears in OIE CH-G logs: `docker logs oie 2>&1 | grep "\[CH-G\]"`
3. Verify eCW received and processed the appointment
4. Reschedule the appointment → verify SIU^S13
5. Cancel the appointment → verify SIU^S15
6. Verify audit log entries in OpenEMR

### Environment-Specific Values

| Setting | Local Dev | Production |
|---------|-----------|------------|
| CH-G destination host | `host.docker.internal` | `10.7.106.3` |
| CH-G destination port | `10017` | `10007` |
| Procedure provider remote_host | `host.docker.internal:10007` | `host.docker.internal:10007` (or `oie:10007`) |
| Procedure provider DorP | `T` (Testing) | `P` (Production) |
| Test receiver | `test_ecw_siu_receiver.py --port 10017` | N/A (eCW is the receiver) |

---

## Related Channels

| Channel | Direction | Port | Purpose |
|---------|-----------|------|---------|
| **CH-F** (ADT Push from OpenEMR) | OpenEMR → OIE → eCW | 6672 → 10005 | Patient demographics push — **should be active before CH-G** |
| **CH-G** (SIU Push from OpenEMR) | OpenEMR → OIE → eCW | 10007 → 10007 | Appointment push to eCW (this document) |
| **CH-H** (ADT Outbound from eCW) | eCW → OIE → OpenEMR | 10006 | Patient registration/update from eCW |
| **CH-K** (SIU Outbound from eCW) | eCW → OIE → OpenEMR | 10008 | Appointment sync from eCW (reverse direction) |
| **CH-N** (Progress Notes from eCW) | eCW → OIE → OpenEMR | 10011 | Progress Notes outbound from eCW (ORU^R01) |

---

## Related Documentation

- [ECW_SIU_Outbound.md](ECW_SIU_Outbound.md) — Reverse direction: eCW → OIE → OpenEMR (CH-K)
- [ECW_ADT_Inbound.md](ECW_ADT_Inbound.md) — ADT push from OpenEMR to eCW (CH-F)
- [ECW_ADT_Outbound.md](ECW_ADT_Outbound.md) — ADT push from eCW to OpenEMR (CH-H)
- [ADT_SIU_PUSH.md](ADT_SIU_PUSH.md) — Original ADT & SIU push implementation documentation
- [HL7_TEMPLATE_ENGINE_ECW_INTEGRATION.md](HL7_TEMPLATE_ENGINE_ECW_INTEGRATION.md) — Template engine documentation
