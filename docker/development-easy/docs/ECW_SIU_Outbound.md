# eCW SIU Outbound Integration (eCW -> OIE -> OpenEMR)

> **Last updated:** June 17, 2026
>
> **Status:** Tested end-to-end on Local Dev environment — working (S12, S13, S15)

## Overview

This document covers the **SIU Outbound** interface — eCW sends HL7 SIU (Scheduling Information Unsolicited) messages outbound to OIE, which forwards them to OpenEMR for creating, updating, or cancelling appointments. When eCW books, reschedules, or cancels an appointment, the SIU message flows outbound from eCW through OIE CH-K channel to OpenEMR's MLLP listener, which processes the scheduling data and manages the appointment record.

**Reference Spec**: `interface/orders/gen_hl7_siu.inc.php` (HL7 SIU message format)

### Supported Message Types

| Event Type | eCW Trigger | OpenEMR Action |
|------------|-------------|----------------|
| `SIU^S12` | Appointment booked in eCW | Create new appointment |
| `SIU^S13` | Appointment rescheduled in eCW | Update existing appointment (or create if not found) |
| `SIU^S15` | Appointment cancelled in eCW | Cancel appointment (set status to `x`) |

---

## Prerequisites

### 1. Patient Must Exist in OpenEMR (Mandatory)

The SIU handler **requires** the patient to already exist in OpenEMR. Unlike the ADT handler (which can auto-create patients), the SIU handler will **reject** the message with an AE (Application Error) if the patient cannot be matched.

This means:
- **ADT channel (CH-H) must be operational before SIU channel (CH-K)** — eCW must first sync patient demographics via ADT^A04, which creates the patient in OpenEMR with a matching `pubpid` (eCW Account Number).
- The patient's `pubpid` field in OpenEMR must match the eCW Account Number sent in PID-2.

### 2. Provider Should Exist in OpenEMR (Recommended, Not Mandatory)

eCW sends the provider in the SIU message in three places:
- **SCH-12** (Placer Contact Person): `NPI^LastName^FirstName`
- **SCH-16** (Filler Contact Person): `NPI^LastName^FirstName`
- **AIG-3** (Resource ID): `NPI^LastName^FirstName`

The handler matches the provider by **NPI** from AIG-3 against the OpenEMR `users` table:

```php
$provrow = sqlQuery("SELECT id FROM users WHERE npi = ?", [$prov_npi]);
```

| Scenario | Result |
|----------|--------|
| Provider NPI matches a user in OpenEMR | Appointment assigned to that provider (`pc_aid = user.id`) |
| Provider NPI not found in OpenEMR | Appointment created but **unassigned** (`pc_aid = 0`) — no error |
| AIG segment missing from message | Appointment created but unassigned (`pc_aid = 0`) — no error |

To have appointments properly assigned, ensure providers exist in OpenEMR's `users` table with matching NPIs **before** SIU messages start flowing.

### 3. Correct Deployment Order

```
Step 1: Enable ADT channel (CH-H) → sync all patients from eCW
Step 2: Configure providers in OpenEMR with matching NPIs
Step 3: Enable SIU channel (CH-K) → sync appointments from eCW
```

### Summary of Prerequisites

| Prerequisite | Required? | What happens if missing |
|---|---|---|
| Patient exists in OpenEMR with matching `pubpid` | **Yes, mandatory** | Message rejected with AE: "Cannot find matching patient" |
| Provider exists in OpenEMR with matching NPI | Recommended | Appointment created but unassigned (`pc_aid = 0`) |
| ADT sync completed before SIU | **Yes** (standard practice) | Patient won't exist, SIU fails |

---

## Data Flow

### Architecture

```
eCW / Test Sender             OIE (Docker)                    OpenEMR (Docker)
+------------------+          +------------------+            +------------------+
|  eCW SIU         |  MLLP    |  CH-K Channel    |   MLLP    |                  |
|  Outbound        |--------->|  Source: :10008   |---------->|  MLLP Listener   |
|  (port 10008)    |          |  Dest: :6661      |           |  (port 6661)     |
|                  |<---------|  ACK Response     |<----------|  ACK Response    |
+------------------+          +------------------+            +------------------+
```

### Step-by-Step Flow

1. **eCW books, reschedules, or cancels an appointment** in their system
2. **eCW sends SIU^S12/S13/S15** via MLLP TCP to OIE on port **10008**
3. **OIE CH-K channel** receives the message on its TCP Listener
4. **Source transformer** logs MSH, SCH, PID, AIG, AIL details with `[CH-K]` prefix
5. **Destination connector** forwards the raw HL7 via MLLP to OpenEMR at `host.docker.internal:6661`
6. **OpenEMR MLLP listener** receives the message and routes SIU messages to `receive_hl7_siu()`
7. **Patient matching**: pubpid (PID-2) first, then SSN+name+DOB+sex, then PID-3 as internal pid
8. **Provider matching**: NPI from AIG-3 matched against `users.npi`
9. **Create, update, or cancel** appointment based on event type (S12/S13/S15)
10. **OpenEMR returns ACK** (AA = success, AE = error) back through the chain
11. **OIE postprocessor** relays ACK back to eCW

### Detailed Code Flow

```
eCW sends SIU^S12/S13/S15 via MLLP TCP
  |
  v
OIE CH-K Channel (port 10008)
  |-- Source transformer: logs segments, stores rawHL7 in channelMap
  |-- Destination: MLLP TCP to host.docker.internal:6661
  |-- Template: ${rawHL7} (forwards as-is, no transformation)
  |
  v
OpenEMR MLLP Listener (port 6661)              [library/mllp_listener.php]
  |-- mllp_dispatch() routes SIU messages       [line 367]
  |
  v
receive_hl7_siu($hl7)                          [library/mllp_inbound_handlers.inc.php]
  |-- Sets _siu_receiving_in_progress flag (loop prevention)
  |-- parse_hl7_segments() → segments
  |-- extract_pid_demographics() → patient data
  |-- Determines event type from MSH-9 (S12/S13/S15)
  |
  v
Patient Matching (3-tier priority)
  |-- 1. pubpid match (PID-2 → patient_data.pubpid)
  |-- 2. SSN + name + DOB + sex (via match_patient())
  |-- 3. PID-3 as internal pid (fallback)
  |-- NO MATCH → return error "Cannot find matching patient" → AE
  |
  v
Provider Matching (AIG-3)
  |-- Extract NPI from AIG-3 first component
  |-- Match against users.npi
  |-- NO MATCH → provider_id = 0 (appointment still created, just unassigned)
  |
  v
Appointment Data Extraction (SCH segment)
  |-- SCH-1:  eCW Appointment ID (stored in pc_hometext as [eCW:xxx])
  |-- SCH-7:  Appointment reason
  |-- SCH-11: Timing (^^duration^start_datetime^end_datetime)
  |-- SCH-25: Appointment status
  |
  v
Event Handling
  |-- S12 → siu_create_appointment()   → INSERT into openemr_postcalendar_events
  |-- S13 → siu_update_appointment()   → UPDATE existing (or INSERT if not found)
  |-- S15 → siu_cancel_appointment()   → SET pc_apptstatus = 'x'
  |
  v
Return ACK (empty string = success → AA, error string → AE)
```

---

## HL7 Message Format (Aligned with gen_hl7_siu.inc.php)

The SIU message format matches `interface/orders/gen_hl7_siu.inc.php` exactly. All 6 segments must be present, all fields in correct positions.

### Complete Message Example (SIU^S12 — New Appointment)

```
MSH|^~\&|ECW|ECW_FACILITY|OPENEMR|DE_FACILITY|20260617100000||SIU^S12|0000042100000|T|2.3
SCH|ECW-1001||||||Office Visit|5^Office Visit|15^min|min|^^15^20260617090000^20260617091500|1234567890^Willis^Sam||||1234567890^Willis^Sam|||||||||-
PID|1|42|42||Khan^Abraham||19021106|M|||123 Main St^^Westboro^MA^01581||(508)508-5085|
PV1|1|O
AIG|1||1234567890^Willis^Sam
AIL|1||Doctors Express
```

### Segment-by-Segment Specification

#### MSH — Message Header

```
MSH|^~\&|<send_app>|<send_fac>|<recv_app>|<recv_fac>|<timestamp>|<security>|SIU^<event>|<ctrl_id>|<proc_id>|2.3
```

| Field | Position | Description | Example |
|-------|----------|-------------|---------|
| Encoding Characters | MSH-2 | Always `^~\&` | `^~\&` |
| Sending Application | MSH-3 | eCW application ID | `ECW` |
| Sending Facility | MSH-4 | eCW facility ID | `ECW_FACILITY` |
| Receiving Application | MSH-5 | OpenEMR application ID | `OPENEMR` |
| Receiving Facility | MSH-6 | OpenEMR facility ID | `DE_FACILITY` |
| Date/Time | MSH-7 | Message timestamp (YYYYMMDDHHmmss) | `20260617100000` |
| Security | MSH-8 | API key (often empty) | |
| Message Type | MSH-9 | `SIU^S12` or `SIU^S13` or `SIU^S15` | `SIU^S12` |
| Message Control ID | MSH-10 | Unique message identifier | `0000042100000` |
| Processing ID | MSH-11 | `T` (Testing) or `P` (Production) | `T` |
| Version ID | MSH-12 | HL7 version | `2.3` |

#### SCH — Scheduling Activity Information (25 fields)

```
SCH|<appt_id>||||||<reason>|<catid>^<category>|<duration>^min|min|^^<duration>^<start>^<end>|<npi>^<lname>^<fname>||||<npi>^<lname>^<fname>||||||||<status>
```

| Field | Position | Description | Example | Handler Usage |
|-------|----------|-------------|---------|---------------|
| Placer Appointment ID | SCH-1 | eCW appointment ID | `ECW-1001` | Stored in `pc_hometext` as `[eCW:ECW-1001]` |
| Filler Appointment ID | SCH-2 | Empty | | |
| Occurrence Number | SCH-3 | Empty | | |
| Placer Group Number | SCH-4 | Empty | | |
| Schedule ID | SCH-5 | Empty | | |
| Event Reason | SCH-6 | Empty | | |
| Appointment Reason | SCH-7 | Reason text | `Office Visit` | → `pc_hometext` (after eCW ID prefix) |
| Appointment Type | SCH-8 | `catid^category_name` | `5^Office Visit` | Category info (handler defaults to catid=5) |
| Appointment Duration | SCH-9 | `minutes^min` | `15^min` | Used for duration calculation |
| Duration Units | SCH-10 | Always `min` | `min` | |
| Timing Quantity | SCH-11 | `^^duration^start_dt^end_dt` | `^^15^20260617090000^20260617091500` | → `pc_eventDate`, `pc_startTime`, `pc_endTime`, `pc_duration` |
| Placer Contact | SCH-12 | `NPI^LastName^FirstName` | `1234567890^Willis^Sam` | Provider reference |
| Placer Contact Phone | SCH-13 | Empty | | |
| Placer Contact Address | SCH-14 | Empty | | |
| Placer Contact Location | SCH-15 | Empty | | |
| Filler Contact | SCH-16 | `NPI^LastName^FirstName` | `1234567890^Willis^Sam` | Provider reference |
| SCH-17 through SCH-24 | SCH-17..24 | Empty (8 fields) | | |
| Filler Status Code | SCH-25 | Appointment status | `-` (pending) | → `pc_apptstatus` |

#### PID — Patient Identification (14 fields)

```
PID|1|<pubpid>|<pid>||<lname>^<fname>^<mname>||<DOB>|<sex>|||<street>^^<city>^<state>^<zip>||<phone_home>|<phone_biz>
```

| Field | Position | Description | Required | Example | Handler Usage |
|-------|----------|-------------|----------|---------|---------------|
| Set ID | PID-1 | Always `1` | O | `1` | Ignored |
| eCW Account Number | PID-2 | **Primary patient identifier** | **R** | `42` | → `pubpid` match (Priority 1) |
| External Patient ID | PID-3 | eCW Vendor MRN | O | `42` | → `ext_pid` (Priority 3 fallback) |
| Alternate Patient ID | PID-4 | Empty | N | | |
| Patient Name | PID-5 | `LastName^FirstName^MiddleInitial` | **R** | `Khan^Abraham` | → name matching (Priority 2) |
| Mother's Maiden Name | PID-6 | Empty | N | | |
| Date of Birth | PID-7 | `YYYYMMDD` | **R** | `19021106` | → DOB matching (Priority 2) |
| Sex | PID-8 | `M`, `F`, or `U` | **R** | `M` | → sex matching (Priority 2) |
| Patient Alias | PID-9 | Empty | N | | |
| Race | PID-10 | Empty | N | | |
| Patient Address | PID-11 | `Street^^City^State^ZIP` | O | `123 Main St^^Westboro^MA^01581` | Informational |
| County Code | PID-12 | Empty | N | | |
| Phone Home | PID-13 | Phone number | O | `(508)508-5085` | Informational |
| Phone Business | PID-14 | Phone number | O | | Informational |

**Note:** PID-2 (pubpid) is the **primary** matching field. SSN is NOT included in SIU messages (only in ADT).

#### PV1 — Patient Visit

```
PV1|1|O
```

| Field | Position | Description | Example |
|-------|----------|-------------|---------|
| Set ID | PV1-1 | Always `1` | `1` |
| Patient Class | PV1-2 | `O` = Outpatient | `O` |

#### AIG — General Resource (Provider)

```
AIG|1||<npi>^<lname>^<fname>
```

| Field | Position | Description | Example | Handler Usage |
|-------|----------|-------------|---------|---------------|
| Set ID | AIG-1 | Always `1` | `1` | |
| Segment Action Code | AIG-2 | Empty | | |
| Resource ID | AIG-3 | `NPI^LastName^FirstName` | `1234567890^Willis^Sam` | NPI matched against `users.npi` → `pc_aid` |

#### AIL — Location Resource (Facility)

```
AIL|1||<facility_name>
```

| Field | Position | Description | Example |
|-------|----------|-------------|---------|
| Set ID | AIL-1 | Always `1` | `1` |
| Segment Action Code | AIL-2 | Empty | |
| Location Resource ID | AIL-3 | Facility name | `Doctors Express` |

---

## Patient Matching Strategy

The SIU handler uses a 3-tier patient matching strategy (same as ADT outbound):

### Priority 1: pubpid (PID-2 — eCW Account Number)

```php
$pubpid_row = sqlQuery(
    "SELECT pid FROM patient_data WHERE pubpid = ? LIMIT 1",
    [$patient['pubpid']]
);
```

This is the primary and most reliable match. The eCW Account Number in PID-2 maps to OpenEMR's `pubpid` (External ID) field. This is populated when the patient is first synced via ADT^A04.

### Priority 2: SSN + Name + DOB + Sex (match_patient)

```php
$ptarr = [
    'ss'    => $patient['ss'],
    'fname' => $patient['fname'],
    'lname' => $patient['lname'],
    'DOB'   => $patient['DOB'],
    'sex'   => $patient['sex'],
];
$patient_id = match_patient($ptarr);
```

Falls back to the existing `match_patient()` function which matches by SSN, name, date of birth, and sex. Since SIU messages typically don't include SSN, this fallback relies primarily on name + DOB + sex.

### Priority 3: PID-3 as Internal pid

```php
$ext_row = sqlQuery(
    "SELECT pid FROM patient_data WHERE pid = ? LIMIT 1",
    [$patient['ext_pid']]
);
```

Last resort — treats PID-3 as an OpenEMR internal `pid` and does a direct lookup.

### No Match → Error

```php
if ($patient_id <= 0) {
    return "SIU: Cannot find matching patient ({$patient['lname']}, {$patient['fname']})";
}
```

Returns AE (Application Error) to the sender. The appointment is NOT created.

---

## Provider Matching

Provider matching is done via the AIG segment:

```php
$provider_id = 0;
if (!empty($segments['AIG'])) {
    $aig = $segments['AIG'][0];
    $prov_parts = explode($d2, $aig[3] ?? '');
    $prov_npi = $prov_parts[0] ?? '';
    if (!empty($prov_npi)) {
        $provrow = sqlQuery("SELECT id FROM users WHERE npi = ?", [$prov_npi]);
        if (!empty($provrow['id'])) {
            $provider_id = (int)$provrow['id'];
        }
    }
}
```

- Extracts NPI from AIG-3 first component
- Looks up `users.npi` in OpenEMR
- If match found → `$provider_id` = user ID → appointment assigned to that provider
- If no match → `$provider_id` = 0 → appointment created but **unassigned** (no error)

---

## Event Handling Details

### SIU^S12 — New Appointment

Function: `siu_create_appointment()` at `mllp_inbound_handlers.inc.php:588`

- Creates a new record in `openemr_postcalendar_events`
- Stores eCW appointment ID in `pc_hometext` as prefix: `[eCW:ECW-1001] Office Visit`
- Defaults: `pc_catid = 5` (Office Visit), `pc_title = 'Office Visit'`
- Facility: auto-selects primary billing facility
- Returns AA (success)

```sql
INSERT INTO openemr_postcalendar_events SET
  uuid = ?, pc_pid = ?, pc_catid = 5, pc_title = 'Office Visit',
  pc_hometext = ?, pc_eventDate = ?, pc_startTime = ?, pc_endTime = ?,
  pc_duration = ?, pc_apptstatus = ?, pc_aid = ?,
  pc_informant = 1, pc_eventstatus = 1, pc_sharing = 1,
  pc_facility = (SELECT id FROM facility ORDER BY billing_location DESC, id ASC LIMIT 1)
```

### SIU^S13 — Modify Appointment

Function: `siu_update_appointment()` at `mllp_inbound_handlers.inc.php:627`

Finds the existing appointment by:
1. **eCW appointment ID** — searches `pc_hometext LIKE '%[eCW:ECW-1001]%'` for the patient
2. **Patient + date fallback** — searches by `pc_pid` + `pc_eventDate` (non-cancelled)

If found → updates date, time, duration, reason, status, provider.
If not found → **creates a new appointment** (falls back to S12 behavior).

```sql
UPDATE openemr_postcalendar_events SET
  pc_eventDate = ?, pc_startTime = ?, pc_endTime = ?, pc_duration = ?,
  pc_hometext = ?, pc_apptstatus = ?, pc_aid = ?
WHERE pc_eid = ?
```

### SIU^S15 — Cancel Appointment

Function: `siu_cancel_appointment()` at `mllp_inbound_handlers.inc.php:681`

Finds the appointment by eCW appointment ID in `pc_hometext` (same as S13).
Sets `pc_apptstatus = 'x'` (cancelled).

If no matching appointment found → logs the event but **does not return an error** (appointment may already be cancelled). Returns AA.

```sql
UPDATE openemr_postcalendar_events SET pc_apptstatus = 'x' WHERE pc_eid = ?
```

---

## Loop Prevention

The SIU handler sets a global flag to prevent infinite re-pushes:

```php
$GLOBALS['_siu_receiving_in_progress'] = true;
```

When OpenEMR receives an outbound SIU from eCW and creates/updates an appointment, this flag prevents the SIU push listener (`siu_push_listener.php`) from generating a SIU^S12/S13 push back to eCW, which would create an infinite loop.

The flag is cleared in the `finally` block after processing completes.

---

## eCW Appointment ID Cross-Reference

The eCW appointment ID (SCH-1) is stored in the `pc_hometext` field with a prefix:

```
[eCW:ECW-1001] Office Visit
```

This allows:
- **S13 (modify)**: Find the appointment by searching `pc_hometext LIKE '%[eCW:ECW-1001]%'`
- **S15 (cancel)**: Same search to find and cancel the correct appointment
- **Audit trail**: The eCW ID is visible in the appointment comments in the OpenEMR UI

---

## OIE Channel Configuration

### CH-K: SIU Outbound from eCW

**File**: `oie/channels/CH-K_MLLP_SIU_Inbound_eCW_Receiver.xml`

| Property | Value |
|----------|-------|
| Channel ID | `ch-k-mllp-siu-inbound-ecw` |
| Channel Name | `CH-K_MLLP_SIU_Inbound_eCW_Receiver` |
| Source | TCP Listener (MLLP) on port **10008** |
| Destination | TCP Sender (MLLP) to `host.docker.internal:6661` |
| Data Type | Raw (forwards HL7 as-is) |
| Template | `${rawHL7}` (no transformation) |
| Response Variable | `Postprocessor` |
| Processing Threads | 5 |
| Max Connections | 10 |
| Charset | UTF-8 |

**Source transformer** logs:
- `[CH-K][SIU]` — message type banner
- `[CH-K][MSH]` — message type, control ID, sending/receiving apps
- `[CH-K][SCH]` — appointment ID, reason, timing, provider
- `[CH-K][PID]` — patient name, pubpid, DOB, sex
- `[CH-K][AIG]` — provider NPI and name
- `[CH-K][AIL]` — facility/location name

**Postprocessor** builds HL7 ACK and puts in `responseMap('Postprocessor')` for relay back to sender.

### Docker Port Mapping

Port 10008 is mapped in `docker-compose.yml`:

```yaml
ports:
  - "10008:10008"  # CH-K: eCW SIU outbound to OpenEMR (SIU^S12/S13/S15)
```

---

## Files Modified/Created

| File | Action | Description |
|------|--------|-------------|
| `library/mllp_inbound_handlers.inc.php` | Modified | Fixed missing `'sex'` key bug in `receive_hl7_siu()`, reordered patient matching to pubpid-first |
| `library/mllp_listener.php` | Modified | Added `fflush()` + `usleep(100ms)` before `fclose()` for ACK relay |
| `oie/channels/CH-K_MLLP_SIU_Inbound_eCW_Receiver.xml` | **New** | OIE channel for eCW SIU outbound on port 10008 |
| `docker/development-easy/test_ecw_siu_sender.py` | **New** | Python MLLP test sender for SIU messages |
| `docker-compose.yml` | Modified | Added port 10008 mapping for OIE |

### Bug Fix: Missing 'sex' Key

The `receive_hl7_siu()` function had a bug where the `$ptarr` array passed to `match_patient()` was missing the `'sex'` key, causing an `Undefined array key "sex"` ErrorException. Fixed by adding `'sex' => $patient['sex']` to the array.

### Bug Fix: Patient Matching Order

Reordered patient matching to prioritize pubpid (eCW Account Number) first, matching the ADT handler pattern:
1. pubpid (PID-2) — most reliable for eCW integration
2. SSN + name + DOB + sex — general matching
3. PID-3 as internal pid — last resort

---

## Importing and Deploying CH-K

### Import via OIE REST API

```bash
# Import CH-K channel
curl -k -X POST "https://localhost:8443/api/channels" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: OpenAPI" \
  -u admin:admin \
  -d @oie/channels/CH-K_MLLP_SIU_Inbound_eCW_Receiver.xml

# Deploy the channel
curl -k -X POST "https://localhost:8443/api/channels/ch-k-mllp-siu-inbound-ecw/_deploy" \
  -H "X-Requested-With: OpenAPI" \
  -u admin:admin
```

Or import manually via the OIE web GUI at `https://localhost:8443`.

### Verify Deployment

```bash
# Check channel status
curl -k -s "https://localhost:8443/api/channels/statuses" \
  -H "X-Requested-With: OpenAPI" \
  -u admin:admin | grep -A5 "ch-k"
```

---

## Testing

### Test Sender Script

**File**: `docker/development-easy/test_ecw_siu_sender.py`

A Python MLLP sender that generates eCW-formatted SIU messages matching the `gen_hl7_siu.inc.php` spec exactly.

#### Basic Usage

```bash
# Send SIU^S12 (new appointment) directly to OpenEMR MLLP listener:
python3 docker/development-easy/test_ecw_siu_sender.py \
  --host localhost --port 6661 --event S12 \
  --pubpid 1 --name "Khan^Abraham" --dob 19021106 --sex M

# Send through OIE (CH-K channel):
python3 docker/development-easy/test_ecw_siu_sender.py \
  --host localhost --port 10008 --event S12 \
  --pubpid 1 --name "Khan^Abraham" --dob 19021106 --sex M

# Send SIU^S13 (modify appointment):
python3 docker/development-easy/test_ecw_siu_sender.py \
  --host localhost --port 6661 --event S13 --appt-id ECW-1001 \
  --pubpid 1 --name "Khan^Abraham" --dob 19021106 --sex M \
  --start 1400 --duration 30 --reason "Follow-up visit"

# Send SIU^S15 (cancel appointment):
python3 docker/development-easy/test_ecw_siu_sender.py \
  --host localhost --port 6661 --event S15 --appt-id ECW-1001 \
  --pubpid 1 --name "Khan^Abraham" --dob 19021106 --sex M
```

#### Full CLI Arguments

| Argument | Default | Description |
|----------|---------|-------------|
| `--host` | `localhost` | Target host |
| `--port` | `10008` | Target port (10008 for OIE, 6661 for direct) |
| `--event` | `S12` | SIU event type (`S12`, `S13`, `S15`) |
| `--pubpid` | `42` | eCW Account Number for PID-2 |
| `--pid` | (same as pubpid) | Patient internal ID for PID-3 |
| `--name` | `Doe^Jane^M` | Patient name (Last^First^MI) |
| `--dob` | `19670502` | Date of birth (YYYYMMDD) |
| `--sex` | `F` | Sex (`M`, `F`, `U`) |
| `--address` | `123 Main St^^Westboro^MA^01581` | Address (Street^^City^State^ZIP) |
| `--phone` | `(508)508-5085` | Phone home |
| `--phone-biz` | (empty) | Phone business |
| `--appt-id` | `ECW-1001` | eCW appointment ID for SCH-1 |
| `--date` | (today) | Appointment date (YYYYMMDD) |
| `--start` | `0900` | Start time (HHMM) |
| `--duration` | `15` | Duration in minutes |
| `--reason` | `Office Visit` | Appointment reason for SCH-7 |
| `--category` | `5^Office Visit` | Appointment type for SCH-8 |
| `--status` | `-` | Appointment status for SCH-25 |
| `--provider` | `1234567890^Willis^Sam` | Provider NPI^Last^First |
| `--facility` | `Doctors Express` | Facility name for AIL-3 |
| `--send-app` | `ECW` | Sending Application (MSH-3) |
| `--send-fac` | `ECW_FAC` | Sending Facility (MSH-4) |
| `--recv-app` | `OPENEMR` | Receiving Application (MSH-5) |
| `--recv-fac` | `DE_FACILITY` | Receiving Facility (MSH-6) |

### End-to-End Test Results

All three event types tested successfully on local dev:

```
# S12 — New Appointment
[SENDER] Result: ACCEPTED (AA)
→ Appointment created: pc_eid=35, pc_hometext="[eCW:ECW-8001] Spec-compliant test"

# S13 — Modify Appointment
[SENDER] Result: ACCEPTED (AA)
→ Same appointment updated: time changed, duration changed, reason changed

# S15 — Cancel Appointment
[SENDER] Result: ACCEPTED (AA)
→ Same appointment cancelled: pc_apptstatus='x'
```

### Verification Queries

```sql
-- Check latest appointments
SELECT pc_eid, pc_pid, pc_aid, pc_eventDate, pc_startTime, pc_endTime,
       pc_duration, pc_apptstatus, pc_hometext
FROM openemr_postcalendar_events
ORDER BY pc_eid DESC LIMIT 10;

-- Check appointments from eCW (by hometext prefix)
SELECT pc_eid, pc_pid, pc_aid, pc_eventDate, pc_startTime, pc_apptstatus, pc_hometext
FROM openemr_postcalendar_events
WHERE pc_hometext LIKE '%[eCW:%'
ORDER BY pc_eid DESC;

-- Verify provider matching by NPI
SELECT id, fname, lname, npi FROM users WHERE npi = '1234567890';

-- Check audit log for SIU events
SELECT date, event, comments FROM log
WHERE event = 'mllp_siu_receive'
ORDER BY date DESC LIMIT 10;
```

### Check OIE Logs

```bash
# View CH-K channel logs
docker logs oie 2>&1 | grep "\[CH-K\]" | tail -30

# Expected output:
# [CH-K][SIU] NEW APPOINTMENT MESSAGE RECEIVED VIA MLLP
# [CH-K][MSH] Type: SIU^S12 | CtrlID: 0000001100000 | From: ECW/ECW_FAC → OPENEMR/DE_FACILITY
# [CH-K][SCH] Appt ID: ECW-1001 | Reason: Office Visit | Start: 20260617090000 | End: 20260617091500
# [CH-K][PID] Patient: Khan, Abraham | PubPID: 1 | DOB: 19021106 | Sex: M
# [CH-K][AIG] Provider: Willis, Sam (NPI: 1234567890)
# [CH-K][AIL] Location: Doctors Express
```

### Verification Checklist

| Test | Expected Result |
|------|----------------|
| S12 with matching patient | Appointment created, AA returned |
| S12 with non-matching patient | No appointment, AE returned |
| S12 with matching provider NPI | Appointment assigned to provider |
| S12 with non-matching provider NPI | Appointment created, `pc_aid = 0` (unassigned) |
| S13 with matching eCW appt ID | Existing appointment updated |
| S13 with no matching appointment | New appointment created (fallback) |
| S15 with matching eCW appt ID | Appointment status set to `x` |
| S15 with no matching appointment | No error, AA returned (already cancelled) |
| Received SIU does NOT trigger SIU push back | Loop prevention flag works |
| OIE logs show `[CH-K]` entries | Source transformer logging works |
| Audit log shows `mllp_siu_receive` events | Audit trail captured |

---

## Troubleshooting

### Appointment not created — "Cannot find matching patient"

- The patient does not exist in OpenEMR, or their `pubpid` doesn't match PID-2.
- **Fix**: Ensure the patient was synced via ADT^A04 first. Check: `SELECT pid, pubpid, fname, lname FROM patient_data WHERE pubpid = '<value>';`

### Appointment created but no provider assigned

- The provider NPI in AIG-3 doesn't match any user in OpenEMR.
- **Fix**: Ensure the provider exists: `SELECT id, fname, lname, npi FROM users WHERE npi = '<npi>';`
- If the provider doesn't exist, create them in OpenEMR with the correct NPI.

### MLLP listener not running

- The MLLP listener is a long-running PHP process that must be started manually.
- **Start**: `docker exec -d openemr php /var/www/localhost/htdocs/openemr/library/mllp_listener.php`
- **Check**: `docker exec openemr ps aux | grep mllp`

### Old code cached in MLLP listener

- After modifying PHP files, the running MLLP listener process still has old code in memory.
- **Fix**: Kill and restart the listener:
  ```bash
  docker exec openemr pkill -f mllp_listener.php
  docker exec -d openemr php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
  ```

### OIE channel not receiving messages

- Check if port 10008 is mapped in `docker-compose.yml`
- Check if the channel is deployed: `curl -k -s "https://localhost:8443/api/channels/statuses" -H "X-Requested-With: OpenAPI" -u admin:admin`
- Test port connectivity: `nc -z localhost 10008`

### ACK not returned through OIE

- Known issue: OIE may not relay the ACK from OpenEMR back to the sender in some configurations.
- The appointment is still created successfully despite no ACK being returned.
- For testing, send directly to port 6661 to verify the ACK response.

### Duplicate appointments on retry

- If eCW retries a failed S12 (e.g., due to no ACK), a duplicate appointment may be created.
- The handler does not currently deduplicate by eCW appointment ID on S12.
- S13 and S15 will correctly find and operate on the existing appointment by eCW ID.

---

## Related Channels

| Channel | Direction | Port | Purpose |
|---------|-----------|------|---------|
| **CH-H** (ADT Outbound from eCW) | eCW → OIE → OpenEMR | 10006 | Patient registration/update — **must be active before CH-K** |
| **CH-K** (SIU Outbound from eCW) | eCW → OIE → OpenEMR | 10008 | Appointment create/modify/cancel (this document) |
| **CH-F** (ADT Push from OpenEMR) | OpenEMR → OIE → eCW | 6672 → 10005 | Patient push to eCW |
| **CH-G** (SIU Push from OpenEMR) | OpenEMR → OIE → eCW | 6673 → 10007 | Appointment push to eCW |
| **CH-N** (Progress Notes from eCW) | eCW → OIE → OpenEMR | 10011 | Progress Notes outbound from eCW (ORU^R01) |

---

## OpenEMR Database Schema

### Appointment Table: `openemr_postcalendar_events`

| Column | Type | SIU Source | Description |
|--------|------|------------|-------------|
| `pc_eid` | int (auto) | — | OpenEMR appointment ID (auto-generated) |
| `uuid` | binary(16) | — | UUID (auto-generated) |
| `pc_pid` | int | Patient match | Patient ID (from matching) |
| `pc_aid` | int | AIG-3 NPI match | Provider ID (0 if unmatched) |
| `pc_catid` | int | — | Category ID (defaults to 5 = Office Visit) |
| `pc_title` | varchar | — | Title (defaults to "Office Visit") |
| `pc_hometext` | text | SCH-1, SCH-7 | `[eCW:xxx] reason` — eCW ID + reason |
| `pc_eventDate` | date | SCH-11 | Appointment date |
| `pc_startTime` | time | SCH-11 | Start time |
| `pc_endTime` | time | SCH-11 | End time |
| `pc_duration` | int | SCH-11 | Duration in seconds |
| `pc_apptstatus` | varchar(1) | SCH-25 | Status (`-` pending, `x` cancelled, etc.) |
| `pc_facility` | int | — | Facility ID (auto-selected, primary billing) |
| `pc_informant` | int | — | Always 1 |
| `pc_eventstatus` | int | — | Always 1 |
| `pc_sharing` | int | — | Always 1 |
