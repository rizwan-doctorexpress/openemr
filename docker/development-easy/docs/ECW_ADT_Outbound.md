# eCW ADT outbound Integration (eCW -> OIE -> OpenEMR)

> **Last updated:** July 28, 2026
>
> **Status:** Tested end-to-end on Live Dev Server (dev-openemr.doctorsexpress.ky) with real eCW — working ✅ (re-validated July 28, 2026 — ADT^A04 and ADT^A08 both confirmed)

## Overview

This document covers the **ADT Inbound** interface — receiving HL7 ADT messages from eClinicalWorks (eCW) via OIE (Mirth Connect 4.5.2) and creating or updating patient records in OpenEMR. When eCW registers or updates a patient, the ADT message flows through OIE CH-H channel to OpenEMR's MLLP listener, which processes the demographics and creates/updates the patient record.

**Reference Spec**: eCW HL7 ADT Outbound Specifications (Jul 2025)

### Supported Message Types

| Event Type | eCW Trigger | OpenEMR Action |
|------------|-------------|----------------|
| `ADT^A04` | Patient registered in eCW | Create new patient (or update if exists) |
| `ADT^A08` | Patient demographics updated in eCW | Update existing patient (or create if not found) |
| `ADT^A28` | (Alternate for A04) | Create new patient (alias for A04) |
| `ADT^A31` | (Alternate for A08) | Update patient (alias for A08) |

---

## Data Flow

### Architecture

```
eCW / Test Sender             OIE (Docker)                    OpenEMR (Docker)
+------------------+          +------------------+            +------------------+
|  eCW ADT         |  MLLP    |  CH-H Channel    |   MLLP    |                  |
|  Outbound        |--------->|  Source: :10006   |---------->|  MLLP Listener   |
|  (port 10006)    |          |  Dest: :6661      |           |  (port 6661)     |
|                  |<---------|  ACK Response     |<----------|  ACK Response    |
+------------------+          +------------------+            +------------------+
```

### Step-by-Step Flow

1. **eCW creates or updates a patient** in their system
2. **eCW sends ADT^A04 or ADT^A08** via MLLP TCP to OIE on port **10006**
3. **OIE CH-H channel** receives the message on its TCP Listener
4. **Source transformer** logs MSH/PID/PV1 details and stores raw HL7 in `channelMap`
5. **Destination connector** forwards the raw HL7 via MLLP to OpenEMR at `host.docker.internal:6661`
6. **OpenEMR MLLP listener** receives the message and routes ADT messages to `receive_hl7_adt()`
7. **Patient matching**: pubpid (PID-2) first, then SSN+name+DOB, then PID-3 as internal pid
8. **Create or update** patient record based on match result and event type
9. **OpenEMR returns ACK** (AA = success, AE = error) back through the chain
10. **OIE postprocessor** builds HL7 ACK and sends back to eCW

### Detailed Code Flow

```
eCW sends ADT^A04/A08 via MLLP TCP
  |
  v
OIE CH-H Channel (port 10006)
  |-- Source transformer: logs segments, stores rawHL7 in channelMap
  |-- Destination: MLLP TCP to host.docker.internal:6661
  |-- Template: ${rawHL7} (forwards as-is, no transformation)
  |
  v
OpenEMR MLLP Listener (port 6661)              [library/mllp_listener.php]
  |-- mllp_dispatch() routes ADT messages
  |
  v
receive_hl7_adt($hl7)                          [library/mllp_inbound_handlers.inc.php]
  |-- Sets _adt_receiving_in_progress flag (loop prevention)
  |-- parse_hl7_segments() → segments
  |-- extract_pid_demographics() → patient data
  |
  v
Patient Matching (3-tier priority)
  |-- 1. pubpid match (PID-2 → patient_data.pubpid)
  |-- 2. SSN + name + DOB + sex (via match_patient())
  |-- 3. PID-3 as internal pid (fallback)
  |
  v
Create or Update patient_data
  |-- Match found → UPDATE demographics
  |-- No match → INSERT new patient (create_patient_from_hl7)
  |-- Ambiguous match (-1) → INSERT new, flag for review
  |
  v
Return ACK (empty string = success → AA, error string → AE)
```

---

## HL7 Message Format (eCW ADT Outbound Spec Aligned)

### Complete Message Example (ADT^A04 — New Patient)

```
MSH|^~\&|ECW|ECW_FACILITY|OPENEMR|DE_FACILITY|20260616152030||ADT^A04|0000042152030|T|2.4
EVN|A04|20260616152030
PID|1|ECW-7779|42||Doe^Jane^M||19670502|F||White|123 High Way^^Westboro^MA^01581||(508)508-5085^test@example.com||English|single|||123456789|||Not Hispanic or Latino
PV1|1|O||||||1234567890^Willis^Sam^M|7489456312^Test^Test^Test|
```

### ADT^A08 Example (Update — Same Format, Different Event Type)

```
MSH|^~\&|ECW|ECW_FACILITY|OPENEMR|DE_FACILITY|20260616152045||ADT^A08|0000042152045|T|2.4
EVN|A08|20260616152045
PID|1|ECW-7779|42||Doe^Jane^M||19670502|F||White|456 New Address^^Boston^MA^02101||(617)555-1234^jane@newmail.com||English|married|||123456789|||Not Hispanic or Latino
PV1|1|O||||||1234567890^Willis^Sam^M||
```

### Minimal Message Example (Only Required Fields)

```
MSH|^~\&|ECW||OPENEMR||20260616152100||ADT^A04|0000099152100|T|2.4
EVN|A04|20260616152100
PID|1||99||Patient^Minimal^||20000615|M|||||(800)111-2222||||||||
PV1|1|||||||||
```

### eCW Spec Sample (From Jul 2025 Documentation)

```
MSH|^~\&|1100|TEST6600|ECW||20230118144700||ADT^A04|109602|T|2.4
EVN|A04|20230118144700
PID|1|7779|ExtMRN||Test^Test^||19670502|F||White|123 HIGH WAY^^Westboro^MA^01581||5085085085^test@gmail.com|||Married||32801465|999999999
PV1|1||TESTL^TESTLOCATION||||1234567890^Willis^Sam,M|7489456312^Test^Test^Test|7489456312^Test^Test^Test|
```

---

## Segment-by-Segment Field Reference

### MSH - Message Header

| Field | Position | Required | Max Len | Description |
|-------|----------|----------|---------|-------------|
| Field Separator | MSH.00 | R | 1 | Always `\|` |
| Encoding Characters | MSH.01 | R | 4 | `^~\&` |
| Sending Application | MSH.02 | R | 15 | eCW vendor code (e.g., `1100`, `ECW`) |
| Sending Facility | MSH.03 | O | 20 | eCW facility ID |
| Receiving Application | MSH.04 | O | 15 | `OPENEMR` |
| Receiving Facility | MSH.05 | O | 20 | Our facility ID |
| Date/Time | MSH.06 | R | 26 | `YYYYMMDDHHmmss` |
| Security | MSH.07 | N | - | Not supported |
| Message Type | MSH.08 | R | 7 | `ADT^A04` / `ADT^A08` / `ADT^A28` / `ADT^A31` |
| Message Control ID | MSH.09 | R | 20 | Unique message ID |
| Processing ID | MSH.10 | R | 3 | `T` (Test) or `P` (Production) |
| Version ID | MSH.11 | R | 8 | `2.4` (eCW supports 2.3-2.5) |

### EVN - Event Type

| Field | Position | Required | Description |
|-------|----------|----------|-------------|
| Event Type Code | EVN.01 | R | `A04`, `A08`, `A28`, or `A31` |
| Recorded Date/Time | EVN.02 | R | Same as MSH.06 |

### PID - Patient Identification

| Field | Position | Required | Max Len | OpenEMR Mapping | Notes |
|-------|----------|----------|---------|-----------------|-------|
| Set ID | PID.01 | O | 4 | (ignored) | Always `1` |
| eCW Account Number | PID.02 | **R** | 20 | `pubpid` | **Primary patient identifier — how we match patients** |
| External Patient ID | PID.03 | O | 30 | `ext_pid` (fallback match) | eCW Vendor MRN |
| Alternate ID | PID.04 | N | - | (ignored) | Not used |
| Patient Name | PID.05 | **R** | 48 | `lname^fname^mname` | Last^First^MI |
| Mother's Maiden | PID.06 | N | - | (ignored) | Not used |
| Date of Birth | PID.07 | O | 26 | `DOB` | `YYYYMMDD` → stored as `YYYY-MM-DD` |
| Sex | PID.08 | O | 1 | `sex` | `M`/`F`/`Male`/`Female` → stored as `Male`/`Female` |
| Patient Alias | PID.09 | N | - | (ignored) | Not used |
| Race | PID.10 | O | 50 | `race` | Race text (e.g., `White`) |
| Address | PID.11 | O | 250 | `street^^city^state^postal_code` | 5 components |
| County Code | PID.12 | N | - | (ignored) | Not used |
| Phone + Email | PID.13 | O | 255 | `phone_home^email` | Phone normalized to `(NNN) NNN-NNNN` |
| Phone Business | PID.14 | O | 30 | `phone_biz` | Normalized to `(NNN) NNN-NNNN` |
| Primary Language | PID.15 | O | 60 | `language` | Language text (e.g., `English`) |
| Marital Status | PID.16 | O | 250 | `status` | Maps to `patient_data.status` |
| Religion | PID.17 | N | - | (ignored) | Not used |
| Account Number | PID.18 | N | - | (ignored) | Not used |
| SSN | PID.19 | O | 30 | `ss` | Digits or dashes → stored as `NNN-NN-NNNN` |
| Driver's License | PID.20 | N | - | (ignored) | Not used |
| Mother's Identifier | PID.21 | N | - | (ignored) | Not used |
| Ethnicity | PID.22 | O | 250 | `ethnicity` | Ethnicity text |

### PV1 - Patient Visit

| Field | Position | Required | Description |
|-------|----------|----------|-------------|
| Set ID | PV1.01 | O | Always `1` |
| Patient Class | PV1.02 | N | Not currently used for inbound |
| Attending Provider | PV1.07 | O | `NPI^Last^First^MI` (not currently mapped to OpenEMR provider) |
| Referring Provider | PV1.08 | O | `NPI^Last^First^MI` (not currently mapped) |

---

## Patient Identification Strategy (PID-2 / PID-3)

### Matching Priority

The inbound ADT handler uses a 3-tier matching strategy:

| Priority | Method | Source | Description |
|----------|--------|--------|-------------|
| 1 | `pubpid` match | PID-2 | SELECT pid FROM patient_data WHERE pubpid = ? |
| 2 | SSN + name + DOB + sex | PID-19, PID-5, PID-7, PID-8 | Uses `match_patient()` from `receive_hl7_results.inc.php` |
| 3 | Internal pid | PID-3 | SELECT pid FROM patient_data WHERE pid = ? (fallback) |

### How It Works

**On ADT^A04/A28 (New Patient)**:
1. Try to match existing patient using 3-tier priority
2. If match found → update demographics (patient already exists, even though eCW says "new")
3. If no match → create new patient with all PID demographics
4. If ambiguous match (-1) → create new, log warning for manual review

**On ADT^A08/A31 (Update)**:
1. Try to match existing patient using 3-tier priority
2. If match found → update demographics
3. If no match → create new patient (patient may not exist yet in OpenEMR)

### Bidirectional Mapping

When combined with the ADT Outbound channel:

```
eCW registers patient "John Smith" (eCW Account: ECW-5001)
  ↓
ADT^A04 inbound with PID-2=ECW-5001
  ↓
OpenEMR creates patient pid=33, pubpid=ECW-5001
  ↓
OpenEMR updates this patient later
  ↓
ADT^A08 outbound with PID-2=ECW-5001, PID-3=33
  ↓
eCW matches on their Account Number ECW-5001
```

### Re-push Prevention

The ADT handler sets `$GLOBALS['_adt_receiving_in_progress'] = true` before modifying patient data. The outbound ADT push listener checks this flag and skips sending when it's set, preventing infinite loops:

```
eCW → OIE → OpenEMR (receive_hl7_adt sets flag)
                 ↓
            patient_data UPDATE (triggers PatientUpdatedEvent)
                 ↓
            adt_push_listener checks flag → SKIP (no outbound push)
```

---

## Files Modified/Created

### Core Files

#### 1. `library/mllp_inbound_handlers.inc.php` (MODIFIED)

The main ADT inbound processing handler.

**Key functions**:

| Function | Purpose |
|----------|---------|
| `receive_hl7_adt($hl7)` | Main entry point — parses, matches patient, creates/updates |
| `extract_pid_demographics($pid, $d2)` | Extracts all PID fields into OpenEMR-compatible array |
| `create_patient_from_hl7($patient)` | INSERTs new patient with all demographics |
| `adt_normalize_phone($phone)` | Normalizes phone to `(NNN) NNN-NNNN` format |
| `adt_normalize_ssn($ss)` | Normalizes SSN to `NNN-NN-NNNN` format |
| `parse_hl7_segments($hl7)` | Generic HL7 parser (shared by ADT/SIU/DFT handlers) |

**Data normalization on inbound**:
- Phone: `5085085085` or `(508)508-5085` → stored as `(508) 508-5085`
- SSN: `123456789` or `123-45-6789` → stored as `123-45-6789`
- Sex: `M`/`MALE` → `Male`, `F`/`FEMALE` → `Female`
- DOB: `19670502` → `1967-05-02`

Note: This is the **opposite** of outbound normalization. Outbound strips formatting for eCW (digits only). Inbound adds formatting for OpenEMR display.

**Updatable fields** (only non-empty values are updated):
```
fname, lname, mname, DOB, sex, street, city, state, postal_code,
phone_home, phone_biz, ss, pubpid, email, race, ethnicity, language, status
```

#### 2. `library/mllp_listener.php` (NOT MODIFIED)

Long-running PHP CLI daemon on port 6661 inside the OpenEMR Docker container. Routes ADT messages to `receive_hl7_adt()` via:

```php
if (stripos($msg_type, 'ADT') !== false) {
    require_once($srcdir . '/mllp_inbound_handlers.inc.php');
    $errmsg = receive_hl7_adt($hl7);
}
```

**Custom error handler** (lines 112-119): Converts E_ALL PHP warnings/notices to `ErrorException`. This means any PHP notice during message processing (like an undefined array key) becomes a caught exception and returns an AE response instead of a corrupted patient record.

**Starting the listener**:
```bash
docker exec -d development-easy-openemr-1 \
  php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
```

**Checking if listener is running**:
```bash
docker exec development-easy-openemr-1 ps aux | grep mllp_listener
```

#### 3. `interface/orders/receive_hl7_results.inc.php` (NOT MODIFIED)

Contains `match_patient()` function used by the ADT handler for SSN-based patient matching.

**Important**: `match_patient()` at line 486 accesses `$ptarr['sex']` — the ADT handler must include `'sex'` in the array passed to this function (see Bugs section).

---

## OIE Channel Configuration

### CH-H: ADT Inbound from eCW

**File**: `oie/channels/CH-H_MLLP_ADT_Inbound_eCW_Receiver.xml`

| Property | Value |
|----------|-------|
| Channel ID | `ch-h-mllp-adt-inbound-ecw` |
| Channel Name | `CH-H_MLLP_ADT_Inbound_eCW_Receiver` |
| Source | TCP Listener (MLLP) on port **10006** |
| Destination Host | `host.docker.internal` |
| Destination Port | `6661` (OpenEMR MLLP listener) |
| Data Type | HL7V2 |
| Queue | Disabled |
| Retry Count | 3 |
| Initial State | STARTED |

### Source Transformer

Logs all inbound message details using raw string parsing (no Mirth HL7 model):

```javascript
// Parses MSH: message type, control ID, sending/receiving apps
// Parses PID: patient name, pubpid (PID-2), ext_pid (PID-3), DOB, sex
// Parses PV1: attending and referring providers
// Stores rawHL7 in channelMap for forwarding
channelMap.put('rawHL7', rawMsg);
channelMap.put('msgCtrlId', msgCtrlId);
channelMap.put('trigEvent', trigEvent);
```

**No transformation is performed** — ADT messages are forwarded as-is to OpenEMR. This differs from CH-N (Progress Notes) which transforms ORU→MDM.

### Destination Connector

- **Type**: TCP Sender (MLLP)
- **Remote Address**: `host.docker.internal` (local dev) / `dev-openemr.doctorsexpress.ky` (prod)
- **Remote Port**: `6661`
- **Template**: `${rawHL7}` (raw HL7 from channelMap)
- **Send timeout**: 30000ms
- **Response timeout**: 30000ms

### Response Transformer

Logs OpenEMR's ACK response (AA/AE/AR and raw message content).

### Postprocessor (ACK back to eCW)

Builds a custom HL7 ACK to return to the sender:

```javascript
// Checks destination result via responseMap.get('d1')
// If destination SENT → AA (Accepted)
// If destination ERROR → AE (Application Error)
// Builds ACK with MSH + MSA segments
// Sets as Postprocessor response
var ackResp = new com.mirth.connect.userutil.Response(new java.lang.String(ack));
ackResp.setStatus(com.mirth.connect.userutil.Status.SENT);
responseMap.put('Postprocessor', ackResp);
```

### Critical XML Structure Requirements

The CH-H channel XML **must** follow the exact structure of the working CH-N channel. Deviating from this structure causes OIE JavaScript compiler errors:

| Requirement | Correct | Incorrect |
|-------------|---------|-----------|
| Source `<pluginProperties>` | `<pluginProperties/>` (empty) | Full `<com.mirth.connect.plugins.datatypes.hl7v2.HL7v2DataTypeProperties>` |
| `<transmissionModeProperties>` | No `version` attribute | `version="4.5.2"` |
| Destination `<queueEnabled>` | `false` | `true` |
| Destination `<sendFirst>` | `false` | `true` |
| Destination `<serverMode>` | `false` | `true` |
| Destination `<maxConnections>` | Empty (`<maxConnections></maxConnections>`) | Numeric value |

### Docker Port Mapping

In `healthcare_setup/docker-compose.yml`:
```yaml
ports:
  - "10006:10006"   # CH-H: eCW ADT inbound to OpenEMR
```

### Importing and Deploying the Channel

```bash
# Copy channel XML into OIE container (avoids path-with-spaces issues)
docker cp /path/to/CH-H_MLLP_ADT_Inbound_eCW_Receiver.xml oie:/tmp/ch-h.xml

# Import channel
docker exec oie curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  -H "Content-Type: application/xml" \
  -X POST "https://localhost:8443/api/channels" \
  --data-binary @/tmp/ch-h.xml

# Deploy all channels
curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  -H "Content-Type: application/json" \
  -X POST "https://localhost:8443/api/channels/_redeployAll"

# Check status
curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  "https://localhost:8443/api/channels/statuses"
```

**OIE API Auth**: `admin:admin` with required header `X-Requested-With: OpenAPI`

---

## Testing

### Test Sender Script

**File**: `docker/development-easy/test_ecw_adt_sender.py`

A Python MLLP sender that simulates eCW's ADT outbound interface. Builds eCW-format ADT messages and sends them via MLLP.

```bash
# Send ADT^A04 (new patient) through OIE CH-H:
python3 test_ecw_adt_sender.py --host localhost --port 10006 --event A04 \
    --pubpid ECW-7779 --pid 42 --name "Doe^Jane^M" --dob 19670502 --sex F \
    --ssn 123456789 --phone "(508)508-5085" --email "test@example.com" \
    --address "123 High Way^^Westboro^MA^01581" \
    --race White --ethnicity "Not Hispanic or Latino" \
    --language English --marital single

# Send ADT^A08 (update) through OIE CH-H:
python3 test_ecw_adt_sender.py --host localhost --port 10006 --event A08 \
    --pubpid ECW-7779 --pid 42 --name "Doe^Jane^M" \
    --phone "(617)555-1234" --address "456 New Address^^Boston^MA^02101"

# Send directly to OpenEMR MLLP listener (bypass OIE):
python3 test_ecw_adt_sender.py --host localhost --port 6661 --event A04 \
    --pubpid TEST-001 --name "Direct^Test^A"

# Send with minimal fields:
python3 test_ecw_adt_sender.py --host localhost --port 10006 --event A04 \
    --name "Minimal^Patient" --dob 20000615 --sex M
```

**Script options**:

| Option | Default | Description |
|--------|---------|-------------|
| `--host` | `localhost` | Target host |
| `--port` | `6672` | Target port (**use 10006 for OIE CH-H, 6661 for direct**) |
| `--event` | `A04` | ADT event type (A04/A08/A11/A28/A31) |
| `--pid` | `42` | Patient internal ID |
| `--pubpid` | (same as pid) | eCW Account Number (maps to PID-2) |
| `--name` | `Doe^Jane^M` | Patient name (Last^First^MI) |
| `--dob` | `19670502` | Date of birth (YYYYMMDD) |
| `--sex` | `F` | Sex (M/F/U) |
| `--ssn` | `123456789` | SSN (digits only) |
| `--phone` | `(508)508-5085` | Home phone |
| `--email` | `test@example.com` | Email address |
| `--address` | `123 High Way^^Westboro^MA^01581` | Address (Addr1^Addr2^City^State^ZIP) |
| `--race` | `White` | Race |
| `--ethnicity` | (empty) | Ethnicity |
| `--language` | `English` | Primary language |
| `--marital` | (empty) | Marital status |
| `--att-provider` | `1234567890^Willis^Sam^M` | Attending provider |

### Testing ADT^A04 (Create Patient)

1. Ensure OIE CH-H channel is deployed and STARTED
2. Ensure OpenEMR MLLP listener is running on port 6661
3. Run the sender script with `--port 10006`
4. Verify ACK response shows `AA`
5. Check patient was created in OpenEMR:
   ```bash
   docker exec development-easy-openemr-1 mysql -u root -proot_password_123 openemr \
     -e "SELECT pid, pubpid, fname, lname, DOB, sex, phone_home, email, race, ethnicity, language, status FROM patient_data ORDER BY pid DESC LIMIT 3"
   ```

### Testing ADT^A08 (Update Patient)

1. Same setup as above
2. Send A04 first to create the patient with a known pubpid
3. Send A08 with the same pubpid but changed demographics (phone, address, etc.)
4. Verify the patient's demographics were updated in the database

### Testing A28/A31 Aliases

```bash
# A28 = alias for A04 (create)
python3 test_ecw_adt_sender.py --port 10006 --event A28 \
    --pubpid ECW-A28-TEST --name "Alias^A28^Test"

# A31 = alias for A08 (update)
python3 test_ecw_adt_sender.py --port 10006 --event A31 \
    --pubpid ECW-A28-TEST --name "Alias^A28^Test" --phone "(999)000-1111"
```

### Comprehensive Test Script (Inside Docker)

**File**: `/tmp/test_adt_comprehensive.php` (run inside OpenEMR container)

```bash
# Copy and run the test script
docker cp test_adt_comprehensive.php development-easy-openemr-1:/tmp/
docker exec development-easy-openemr-1 php /tmp/test_adt_comprehensive.php
```

This tests:
1. ADT^A04 with full data + provider (verify all fields populated)
2. ADT^A04 with minimal data, no provider (verify clean empty fields)
3. ADT^A08 update on patient 1 (verify demographics updated)

### Verification Checklist

| Test | Expected Result |
|------|----------------|
| A04 with all fields | Patient created, all demographics populated |
| A04 with minimal fields | Patient created, empty optional fields |
| A08 on existing patient | Demographics updated (phone, address, etc.) |
| A28 (alias A04) | Patient created (same as A04) |
| A31 (alias A08) | Patient updated (same as A08) |
| Duplicate pubpid A04 | Existing patient updated (not duplicated) |
| Phone normalization | `5085085085` → stored as `(508) 508-5085` |
| SSN normalization | `123456789` → stored as `123-45-6789` |
| Sex normalization | `M` → `Male`, `F` → `Female` |
| DOB normalization | `19670502` → `1967-05-02` |
| Re-push prevention | Inbound ADT does NOT trigger outbound ADT push |
| OIE logs | `[CH-H]` entries showing message details |
| OpenEMR audit log | `mllp_adt_receive` events for each message |

---

## Test Results (Local Dev Environment)

### Test 1: End-to-End via OIE (June 16, 2026)

Sent ADT^A04 through OIE CH-H channel to OpenEMR.

**Command**:
```bash
python3 test_ecw_adt_sender.py --host localhost --port 10006 --event A04 \
    --pubpid ECW-OIE-FINAL --name "Chen^Linda^M" --dob 19880315 --sex F \
    --ssn 987654321 --phone "(555)123-4567" --email "linda@test.com" \
    --address "100 Main St^^Boston^MA^02101" --race White \
    --language English --marital single
```

**Result**: ACK AA received

**OIE Logs**:
```
[CH-H][ADT] INBOUND ADT FROM eCW
[CH-H][MSH] Type: ADT^A04 | CtrlID: 0000042162030 | From: OPENEMR/DE_FACILITY | To: ECW/
[CH-H][ADT] Action: REGISTER (New Patient)
[CH-H][PID] Name: Chen^Linda^M | PID-2(pubpid): ECW-OIE-FINAL | PID-3(extID): 42 | DOB: 19880315 | Sex: F
[CH-H] Forwarding to OpenEMR MLLP listener (host.docker.internal:6661)
[CH-H][POST] ADT^A04 | CtrlID: 0000042162030 | DestStatus: SENT | ACK: AA
```

**Patient created in OpenEMR**:

| Field | Value |
|-------|-------|
| pid | 32 |
| pubpid | ECW-OIE-FINAL |
| fname | Linda |
| lname | Chen |
| mname | M |
| DOB | 1988-03-15 |
| sex | Female |
| phone_home | (555) 123-4567 |
| email | linda@test.com |
| race | White |
| ss | 987-65-4321 |
| street | 100 Main St |
| city | Boston |
| state | MA |
| postal_code | 02101 |

---

## Test Results (Live Dev Server — July 16, 2026)

Live end-to-end testing performed with real eCW. eCW was configured to send ADT messages to OIE on the live server at `195.26.240.104:10006`. OpenEMR MLLP listener was running on `dev-openemr.doctorsexpress.ky:6661`.

### Pre-test Fix Applied

CH-H destination was `host.docker.internal:6661` (local dev config, does not work on live server). Updated to `dev-openemr.doctorsexpress.ky:6661` via OIE Admin UI before testing. See Bug #6 for full details.

### Test 1: ADT^A04 (New Patient) — Real eCW

eCW triggered an ADT^A04 from their live system for a new patient registration.

**OIE Logs**:
```
[CH-H][ADT] INBOUND ADT FROM eCW
[CH-H][MSH] Type: ADT^A04 | From: ECW/ | To: OPENEMR/
[CH-H][ADT] Action: REGISTER (New Patient)
[CH-H][PID] Name: <patient name> | PID-2(pubpid): <eCW account> | DOB: <dob> | Sex: <sex>
[CH-H] Forwarding to OpenEMR MLLP listener (dev-openemr.doctorsexpress.ky:6661)
[CH-H][POST] ADT^A04 | DestStatus: SENT | ACK: AA
```

**Result**: ACK AA returned to eCW. Patient created in OpenEMR with demographics from PID segment.

### Test 2: ADT^A08 (Update Patient) — Real eCW

eCW sent an ADT^A08 to update demographics for an existing patient.

**OIE Logs**:
```
[CH-H][ADT] INBOUND ADT FROM eCW
[CH-H][MSH] Type: ADT^A08 | From: ECW/ | To: OPENEMR/
[CH-H][ADT] Action: UPDATE (Demographics)
[CH-H] Forwarding to OpenEMR MLLP listener (dev-openemr.doctorsexpress.ky:6661)
[CH-H][POST] ADT^A08 | DestStatus: SENT | ACK: AA
```

**Result**: ACK AA returned to eCW. Patient demographics updated in OpenEMR.

### Summary

| Test | Message | Result | Notes |
|------|---------|--------|-------|
| New patient from real eCW | ADT^A04 | **ACK AA — Pass** | Patient created in OpenEMR |
| Update patient from real eCW | ADT^A08 | **ACK AA — Pass** | Demographics updated |

---

## Test Results (Live Dev Server — July 28, 2026 Re-validation)

Full end-to-end re-test performed after eCW team resolved connectivity issues reported July 22. All ADT message types confirmed working with real eCW at production infrastructure.

**Infrastructure**:
- OIE: `195.26.240.104:8443` (CH-H on port 10006)
- OpenEMR: `dev-openemr.doctorsexpress.ky` (MLLP listener port 6661)
- Test patient: Adt, Test P20 | eCW Account No. 56138

### Test 1: ADT^A04 (New Patient Registration) — Real eCW

eCW triggered an ADT^A04 when patient Adt P20 (Acc No. 56138) was registered.

**OIE CH-H Log**:
```
[CH-H][ADT] INBOUND ADT FROM eCW
[CH-H][MSH] Type: ADT^A04 | From: ECW/ | To: OPENEMR/
[CH-H][ADT] Action: REGISTER (New Patient)
[CH-H][PID] Name: Adt^Test P20 | PID-2(pubpid): 56138 | DOB: <dob> | Sex: <sex>
[CH-H] Forwarding to OpenEMR MLLP listener (dev-openemr.doctorsexpress.ky:6661)
[CH-H][POST] ADT^A04 | DestStatus: SENT | ACK: AA
```

**Result**: ACK AA returned to eCW. Patient created in OpenEMR with demographics from PID segment. ✅

### Test 2: ADT^A08 (Demographics Update) — Real eCW

eCW triggered an ADT^A08 when patient Adt P20 demographics were updated in eCW.

**OIE CH-H Log**:
```
[CH-H][ADT] INBOUND ADT FROM eCW
[CH-H][MSH] Type: ADT^A08 | From: ECW/ | To: OPENEMR/
[CH-H][ADT] Action: UPDATE (Demographics)
[CH-H][PID] Name: Adt^Test P20 | PID-2(pubpid): 56138
[CH-H] Forwarding to OpenEMR MLLP listener (dev-openemr.doctorsexpress.ky:6661)
[CH-H][POST] ADT^A08 | DestStatus: SENT | ACK: AA
```

**Result**: ACK AA returned to eCW. Patient demographics updated in OpenEMR. ✅

### Summary

| Test | Message | Result | Notes |
|------|---------|--------|-------|
| New patient registration | ADT^A04 | **ACK AA — Pass ✅** | Patient Adt P20 (pubpid 56138) created in OpenEMR |
| Demographics update | ADT^A08 | **ACK AA — Pass ✅** | Demographics updated for existing patient |

---

## Bugs Found and Fixed

### 1. `Undefined array key "sex"` (Critical — AE Response)

**Problem**: `match_patient()` in `receive_hl7_results.inc.php:486` accesses `$ptarr['sex']`:
```php
$in_sex = strtoupper($ptarr['sex']) == 'M' ? 'Male' : 'Female';
```

But `receive_hl7_adt()` didn't include `'sex'` in the `$ptarr` array passed to `match_patient()`. The MLLP listener's custom error handler (line 112-119) converts this PHP notice into an `ErrorException`, which gets caught and returned as an AE (Application Error) response.

**Fix**: Added `'sex' => $patient['sex']` to the array in `receive_hl7_adt()`:
```php
$ptarr = [
    'ss'    => $patient['ss'],
    'fname' => $patient['fname'],
    'lname' => $patient['lname'],
    'DOB'   => $patient['DOB'],
    'sex'   => $patient['sex'],   // <-- ADDED
];
$match_pid = match_patient($ptarr);
```

### 2. OIE CH-H Transformer Compile Error: `'try' without 'catch' or 'finally'`

**Problem**: The initial CH-H channel XML used full `<com.mirth.connect.plugins.datatypes.hl7v2.HL7v2DataTypeProperties>` inside `<pluginProperties>` on the source connector, plus `version="4.5.2"` on `<transmissionModeProperties>`. This caused OIE's JavaScript compiler to generate malformed wrapper code around the transformer script.

**Fix**: Rewrote CH-H XML to exactly match the working CH-N channel structure:
- Empty `<pluginProperties/>` on source and destination connectors
- No `version` attribute on `<transmissionModeProperties>`
- `<queueEnabled>false</queueEnabled>` and `<sendFirst>false</sendFirst>`
- `<serverMode>false</serverMode>` on destination

### 3. Port 10006 Conflict — Python Test Receiver Intercepting Messages

**Problem**: The Python test receiver script (`test_ecw_adt_receiver.py`) was manually started with `--port 10006`, binding to the same port before Docker's OIE container port mapping. All MLLP connections to port 10006 were intercepted by the Python script and never reached OIE.

**Symptoms**: Messages got AA responses (from the Python script), but no patient was created in OpenEMR and no `[CH-H]` entries appeared in OIE logs.

**Fix**: Killed the Python receiver process. The script defaults to port 10005 — no code change needed. When testing, always check `lsof -i :10006` to verify nothing else is bound to that port.

### 4. PID Field Alignment in Test Sender (Minor)

**Problem**: The test sender script had `|||{language}` (3 pipes) after PID-13, creating an extra empty field. This shifted language to PID-16, marital to PID-17, SSN to PID-20, and ethnicity to PID-23.

**Fix**: Changed to `||{language}` (2 pipes) — one empty field for PID-14 (business phone), then language at PID-15, marital at PID-16:
```python
# Before (wrong — extra pipe):
f"||{pid13}|||{language}|{marital}|||{ssn}|||{ethnicity}"

# After (correct):
f"||{pid13}||{language}|{marital}|||{ssn}|||{ethnicity}"
```

### 5. Channel Import via Stdin Pipe Failed

**Problem**: `curl --data-binary @- < /path/with spaces/file.xml` didn't pipe properly through Docker exec due to the spaces in the file path.

**Fix**: Use `docker cp` to copy the XML into the OIE container first, then import from within:
```bash
docker cp "/path/to/ch-h.xml" oie:/tmp/ch-h.xml
docker exec oie curl -sk ... --data-binary @/tmp/ch-h.xml "https://localhost:8443/api/channels"
```

### 6. CH-H Destination Was `host.docker.internal` on Live Server (Breaking)

**Problem**: When CH-H was first deployed to the live OIE server (195.26.240.104), the destination address was left as `host.docker.internal`. This hostname only resolves inside local Docker setups — it maps to the host machine's loopback gateway. On the live OIE server, `host.docker.internal` does not resolve to `dev-openemr.doctorsexpress.ky`, so every forwarded ADT message failed at the destination connector with a connection error.

**Symptoms**: `[CH-H][POST] DestStatus: ERROR` for every message. The OpenEMR MLLP listener on port 6661 never received any data even though OIE was running and messages were arriving from eCW.

**Fix**: Updated the CH-H destination address on the live OIE server to `dev-openemr.doctorsexpress.ky` (port 6661). Done via the OIE Admin UI: Channels → CH-H → Edit → Destinations tab → update Remote Address → Save and redeploy.

**Prevention**: The `Live Deployment Guide` already documents the correct value per environment (see environment-specific table). Always set `<remoteAddress>` in the channel XML to the correct hostname for the target environment before deploying. Never use `host.docker.internal` in a non-local environment.

---

## Troubleshooting

### No patient created after sending ADT

1. **Check MLLP listener is running**:
   ```bash
   docker exec development-easy-openemr-1 ps aux | grep mllp_listener
   ```
   If not running, start it:
   ```bash
   docker exec -d development-easy-openemr-1 \
     php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
   ```

2. **Check OIE CH-H channel is STARTED**:
   ```bash
   curl -sk -u admin:admin -H "X-Requested-With: OpenAPI" \
     "https://localhost:8443/api/channels/statuses" | python3 -m json.tool
   ```

3. **Check MLLP listener log**:
   ```bash
   docker exec development-easy-openemr-1 \
     cat /var/www/localhost/htdocs/openemr/library/mllp_listener.log | tail -30
   ```

4. **Check for port conflicts** (nothing else bound to 10006):
   ```bash
   lsof -i :10006
   ```
   Should only show Docker — kill any other process.

### AE (Application Error) response

1. Check MLLP listener log for the error message
2. Common causes:
   - Missing `'sex'` key in match_patient call (fixed — see Bug #1)
   - Database connection error
   - Required field (PID-5 patient name) is empty

### Messages reach OIE but not OpenEMR

1. Check OIE logs for `[CH-H]` entries:
   ```bash
   docker logs oie 2>&1 | grep "\[CH-H\]" | tail -20
   ```

2. If `[CH-H][POST] DestStatus: ERROR` — OpenEMR's MLLP listener is not reachable on port 6661

3. Verify network connectivity from OIE to OpenEMR:
   ```bash
   docker exec oie curl -s http://host.docker.internal:6661 || echo "unreachable"
   ```

### AA response but wrong/missing fields

1. Verify the PID field positions in the incoming message are correct
2. Check the sender script's PID line alignment (see Bug #4)
3. Query the database directly:
   ```sql
   SELECT pid, pubpid, fname, lname, mname, DOB, sex, phone_home, phone_biz,
          email, street, city, state, postal_code, ss, race, ethnicity, language, status
   FROM patient_data
   ORDER BY pid DESC LIMIT 5;
   ```

### OIE channel shows compile error after import

1. Verify the channel XML follows the required structure (see "Critical XML Structure Requirements")
2. Delete and reimport:
   ```bash
   # Delete
   curl -sk -u admin:admin -H "X-Requested-With: OpenAPI" \
     -X DELETE "https://localhost:8443/api/channels/ch-h-mllp-adt-inbound-ecw"

   # Reimport
   docker cp ch-h.xml oie:/tmp/ch-h.xml
   docker exec oie curl -sk -u admin:admin \
     -H "X-Requested-With: OpenAPI" \
     -H "Content-Type: application/xml" \
     -X POST "https://localhost:8443/api/channels" \
     --data-binary @/tmp/ch-h.xml

   # Redeploy
   curl -sk -u admin:admin -H "X-Requested-With: OpenAPI" \
     -H "Content-Type: application/json" \
     -X POST "https://localhost:8443/api/channels/_redeployAll"
   ```

### Audit Log Query

```sql
-- Check ADT inbound events
SELECT id, date, event, CONVERT(comments USING utf8) AS comments
FROM log
WHERE event = 'mllp_adt_receive'
ORDER BY id DESC
LIMIT 10;
```

---

## Live Deployment Guide (Dev & Production)

### What to Tell DevOps

Here is exactly what needs to happen to deploy this on live dev and live production environments.

### Part A: Code Changes (Git — Merge the Branch)

These files have been modified and need to be merged via PR:

| File | Changes |
|------|---------|
| `library/mllp_inbound_handlers.inc.php` | Added `'sex'` key to match_patient call in receive_hl7_adt() |
| `docker/development-easy/test_ecw_adt_sender.py` | Fixed PID field alignment (|||→||) |

**Branch**: `de-theme-trial` (current working branch)

### Part B: MLLP Listener (Must Be Running)

The MLLP listener must be running on port 6661 inside the OpenEMR container. It's a long-running PHP CLI process that needs to be started manually (or via a process supervisor):

```bash
docker exec -d <openemr-container> \
  php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
```

**For production**: Consider using `supervisord` or a Docker entrypoint script to ensure the listener auto-starts and restarts on failure.

### Part C: OIE Setup

#### C1. Port mapping in docker-compose.yml

```yaml
# Add to the oie service ports section:
ports:
  - "10006:10006"   # CH-H: eCW ADT inbound to OpenEMR
```

Then recreate the OIE container (**must be `up -d`, not just `restart`**):
```bash
cd /path/to/healthcare_setup
docker compose up -d oie
```

#### C2. Update CH-H channel XML for the target environment

Before importing, edit the destination address in the channel XML:

**For LIVE DEV**:
```xml
<remoteAddress>dev-openemr.doctorsexpress.ky</remoteAddress>
<remotePort>6661</remotePort>
```

**For LIVE PRODUCTION**:
```xml
<remoteAddress>openemr.doctorsexpress.ky</remoteAddress>
<remotePort>6661</remotePort>
```

#### C3. Import and deploy the channel

```bash
# Copy into container
docker cp CH-H_MLLP_ADT_Inbound_eCW_Receiver.xml oie:/tmp/ch-h.xml

# Delete old channel if it exists
docker exec oie curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  -X DELETE "https://localhost:8443/api/channels/ch-h-mllp-adt-inbound-ecw"

# Import
docker exec oie curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  -H "Content-Type: application/xml" \
  -X POST "https://localhost:8443/api/channels" \
  --data-binary @/tmp/ch-h.xml

# Deploy
curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  -H "Content-Type: application/json" \
  -X POST "https://<OIE_HOST>:8443/api/channels/_redeployAll"

# Verify STARTED
curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  "https://<OIE_HOST>:8443/api/channels/statuses"
```

### Part D: eCW Configuration

eCW needs to configure their ADT outbound interface to point to OIE:

| Setting | Value |
|---------|-------|
| Target Host | `<OIE_PUBLIC_IP>` |
| Target Port | `10006` |
| Protocol | MLLP |
| Message Type | ADT^A04, ADT^A08 |

### Part E: Verification After Deployment

1. **Send a test ADT^A04**:
   ```bash
   python3 test_ecw_adt_sender.py --host <OIE_HOST> --port 10006 --event A04 \
       --pubpid TEST-DEPLOY-001 --name "Deploy^Test^A" --dob 19900101 --sex M
   ```

2. **Check OIE logs**:
   ```bash
   docker logs oie 2>&1 | grep "\[CH-H\]" | tail -20
   ```

3. **Check OpenEMR database**:
   ```sql
   SELECT pid, pubpid, fname, lname FROM patient_data WHERE pubpid = 'TEST-DEPLOY-001';
   ```

4. **Check audit log**:
   ```sql
   SELECT id, date, event, comments FROM log WHERE event = 'mllp_adt_receive' ORDER BY id DESC LIMIT 5;
   ```

5. **Send a test ADT^A08** (update the test patient):
   ```bash
   python3 test_ecw_adt_sender.py --host <OIE_HOST> --port 10006 --event A08 \
       --pubpid TEST-DEPLOY-001 --name "Deploy^Test^A" --phone "(999)888-7777"
   ```

6. **Verify update**:
   ```sql
   SELECT phone_home FROM patient_data WHERE pubpid = 'TEST-DEPLOY-001';
   -- Should show: (999) 888-7777
   ```

### Summary Checklist for DevOps

| Step | Where | What | Action |
|------|-------|------|--------|
| 1 | Git | Merge PR with code changes | `git pull` on live |
| 2 | OpenEMR Docker | Ensure MLLP listener is running | `docker exec -d ... php mllp_listener.php` |
| 3 | OIE docker-compose | Add port `10006:10006` | Edit yaml, `docker compose up -d oie` |
| 4 | OIE channel XML | Set destination host for environment | Edit XML before import |
| 5 | OIE API | Import + deploy CH-H channel | See Part C3 |
| 6 | eCW | Configure ADT outbound to OIE:10006 | eCW admin panel |
| 7 | Verify | Send test A04 + A08, check DB + logs | See Part E |

### Environment-Specific Values

| Placeholder | Description | Local Dev | Production |
|-------------|-------------|-----------|------------|
| `<OIE_HOST>` | OIE server | `localhost` | `195.26.240.104` |
| `<OPENEMR_HOST>` | OpenEMR from OIE | `host.docker.internal` | `dev-openemr.doctorsexpress.ky` |
| OIE Port | CH-H listener | `10006` | `10006` |
| OpenEMR Port | MLLP listener | `6661` | `6661` |

---

## Relationship to ADT Outbound

The ADT Inbound (this document) and [ADT Outbound](./ECW_ADT_Outbound.md) form a **bidirectional** patient demographics sync:

| Direction | Channel | Port | Trigger | Handler |
|-----------|---------|------|---------|---------|
| **Outbound** (OpenEMR → eCW) | CH-F | 10005 | Patient create/update in OpenEMR | `gen_hl7_adt.inc.php` + `adt_push_listener.php` |
| **Inbound** (eCW → OpenEMR) | CH-H | 10006 | Patient create/update in eCW | `mllp_inbound_handlers.inc.php` |

**Loop prevention**: The inbound handler sets `$GLOBALS['_adt_receiving_in_progress']` which the outbound listener checks before sending. This prevents: eCW → OpenEMR (inbound) → OpenEMR → eCW (outbound) infinite loop.

---

## Related Documentation

| Document | Description |
|----------|-------------|
| [ECW_ADT_Outbound.md](./ECW_ADT_Outbound.md) | ADT outbound push (OpenEMR → OIE → eCW) |
| [ECW_Progress_Notes_Inbound.md](./ECW_Progress_Notes_Inbound.md) | Progress Notes inbound (eCW ORU^R01 → OIE → OpenEMR MDM^T02) |
| [ADT_SIU_PUSH.md](./ADT_SIU_PUSH.md) | ADT & SIU push implementation overview |
| [MLLP_INBOUND_LISTENER.md](./MLLP_INBOUND_LISTENER.md) | MLLP listener daemon implementation |
