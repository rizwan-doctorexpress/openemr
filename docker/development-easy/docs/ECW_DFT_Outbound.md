# eCW DFT Outbound — Full Implementation & Testing Guide

> **Last updated:** July 24, 2026
>
> **Status:** Tested end-to-end on Production environment — working ✅

---

## 1. Overview

eClinicalWorks (eCW) sends billing/charge transactions as **DFT^P03** messages when charges are posted to a patient encounter. This implementation enables OpenEMR to receive those charges via OIE (Mirth Connect) channel CH-J, which forwards the message to OpenEMR's MLLP listener on port 6661. The MLLP listener's `receive_hl7_dft()` handler processes each FT1 segment and inserts billing entries into the `billing` table.

This is the **inbound direction** (eCW → OpenEMR). The outbound direction (OpenEMR → eCW) is handled separately by CH-I.

### Reference Specification

**eCW HL7 DFT Specification — DFT^P03 Billing/Charge Transaction**

---

## 2. How to Trigger a DFT Message in eCW (UI Steps)

> **Confirmed by eCW team (Sophia Bonner, July 22, 2026):**
> The DFT^P03 trigger is **locking the progress note**. The progress note must be tied to an appointment on the resource schedule.

### Step-by-Step: Trigger DFT from eCW UI

**Step 1 — Go to Schedule**
- Open eCW → click **Schedule** in the main menu

**Step 2 — Create or find an appointment**
- Find an existing appointment for the patient, or right-click a time slot → **New Appointment**
- Fill in: Patient, Provider, Visit Type, Facility → click **OK**

**Step 3 — Change Visit Status to ARR**
- Open the appointment → change **Visit Status** from `PEN (Pending)` → `ARR (Arrived)`
- Click **Refresh/Save** — this enables the Progress Note

**Step 4 — Open the Progress Note**
- Right-click the appointment on the schedule → **Start Visit** or **Open Note**
- The Progress Note window opens

**Step 5 — Add billing codes in Superbill**
- Inside the Progress Note → click **Superbill** tab at the top
- Click **Add ICD** → search and select a diagnosis (e.g., `Z00.00`)
- Click **Add CPT** → search and select a procedure (e.g., `99213`)
- Save/Done inside Superbill → return to Progress Note

**Step 6 — Lock the Progress Note**
- Bottom of the Progress Note screen → click **Lock** (or **Sign & Lock**)
- This is the exact action that fires **DFT^P03** to OIE

**Step 7 — Verify in eCW OUTBOUND DFT dashboard**
- Billing → **OUTBOUND DFT** → confirm new entry with **Status = Success**

**Step 8 — Retransmit without new appointment (optional)**
- Billing → **Retransmission Utility** → select interface **Open EMR DFTBI**
- Find the DFT entry → click **Retransmit**
- Useful for re-testing without creating a new appointment

> **Important:** The patient's eCW Account Number (visible in patient demographics) maps to `pubpid` in OpenEMR. The patient must exist in OpenEMR with a matching `pubpid` for the DFT to be processed successfully.

---

## 3. User Journey — End-to-End Flow

### Step 1: Progress note locked in eCW

1. Provider completes a visit and locks the progress note in eCW
2. eCW packages the billing charges from the Superbill as a **DFT^P03** HL7 message
3. The **Open EMR DFTBI** outbound interface transmits the message

### Step 2: eCW transmits DFT^P03

4. eCW sends the message via **MLLP TCP** to OIE on port **10010**
5. Each FT1 segment carries one charge line: procedure code, fee, units, modifier, diagnosis
6. eCW OUTBOUND DFT dashboard shows **Status = Success** when transmitted

### Step 3: OIE receives and forwards

6. OIE CH-J channel receives the DFT^P03 on port 10010
7. The source transformer logs MSH, EVN, PID, PV1, and all FT1 segments with `[CH-J]` prefix
8. No transformation is needed — the message is forwarded as-is to OpenEMR
9. OIE sends the raw HL7 to OpenEMR's MLLP listener on port **6661**

### Step 4: OpenEMR receives and processes

10. OpenEMR's MLLP listener receives the DFT^P03 message
11. `mllp_dispatch()` routes DFT messages to `receive_hl7_dft()`
12. Patient is matched by pubpid (PID-2) → SSN+name+DOB → pid (PID-3)
13. Encounter is resolved from PV1-19; if not found or empty, a new encounter is auto-created via `create_encounter_for_dft()`
14. Each FT1 segment is processed by `process_ft1_charge()`:
    - Code type auto-detected: CPT4 (numeric codes like 99213) or HCPCS (alpha codes like J0696)
    - Code, fee, units, modifier, and diagnosis are extracted and inserted into the `billing` table
15. Audit log entry created: `mllp_dft_receive`
16. OpenEMR returns **ACK AA** (Accepted) to OIE

### Step 5: ACK propagates back

17. OIE's postprocessor receives the AA from OpenEMR
18. OIE builds an ACK and returns it to eCW
19. eCW marks the charge as transmitted

### Flow Diagram

```
eCW EHR                     OIE (Mirth Connect)              OpenEMR
    |                              |                              |
    | [Charge posted]              |                              |
    | [eCW sends DFT^P03]         |                              |
    |----------------------------->|                              |
    |   MLLP TCP (port 10010)     |                              |
    |                              | [CH-J Channel]               |
    |                              | [Log MSH/PID/PV1/FT1]       |
    |                              | [No transform needed]        |
    |                              | [Forward raw HL7]            |
    |                              |----------------------------->|
    |                              |   MLLP TCP (port 6661)       |
    |                              |                              | [MLLP Listener]
    |                              |                              | [Route to receive_hl7_dft()]
    |                              |                              | [Match patient by pubpid]
    |                              |                              | [Find/create encounter]
    |                              |                              | [Process FT1 → billing table]
    |                              |   [ACK AA]                   |
    |                              |<-----------------------------|
    |   [ACK AA]                   |                              |
    |<-----------------------------|                              |
    |                              |                              |
    | [eCW marks "Transmitted"]    |                              |
    |                              |                              | [Charges visible in Fee Sheet]
```

---

## 3. eCW DFT^P03 Message Format

### Transaction Structure

| Segment | Description | Required |
|---------|-------------|----------|
| **MSH** | Message Header | Yes |
| **EVN** | Event Type | Yes |
| **PID** | Patient Identification | Yes |
| **PV1** | Patient Visit | Yes |
| **FT1** | Financial Transaction (one per charge line) | Yes (1+) |

### MSH — Message Header

| Field | Name | Value | R/O |
|-------|------|-------|-----|
| MSH.01 | Encoding Characters | `^~\&` | R |
| MSH.02 | Sending Application | `ECW` | R |
| MSH.03 | Sending Facility | `ECWFAC` | O |
| MSH.04 | Receiving Application | `OPENEMR` | O |
| MSH.05 | Receiving Facility | `DE_FACILITY` | O |
| MSH.06 | Message Date/Time | `YYYYMMDDHHMMSS` | R |
| MSH.08 | Message Type | `DFT^P03` | R |
| MSH.09 | Message Control ID | Unique ID (max 11 chars) | R |
| MSH.10 | Processing ID | `T` (Test) / `P` (Production) | O |
| MSH.11 | Version ID | `2.3` | R |

### EVN — Event Type

| Field | Name | Value | R/O |
|-------|------|-------|-----|
| EVN.01 | Event Type Code | `P03` | R |
| EVN.02 | Event Date/Time | `YYYYMMDDHHMMSS` | R |

### PID — Patient Identification

| Field | Name | Value | R/O |
|-------|------|-------|-----|
| PID.01 | Set ID | `1` | R |
| PID.02 | Patient External ID | **eCW Account Number** (maps to OpenEMR `pubpid`) | R |
| PID.03 | Patient Internal ID | Patient internal ID (MRN) | O |
| PID.05 | Patient Name | `LastName^FirstName^MI` | R |
| PID.07 | Date of Birth | `YYYYMMDD` | R |
| PID.08 | Sex | `M` / `F` / `U` | R |
| PID.11 | Patient Address | `Street^^City^State^Zip` | O |
| PID.13 | Phone (Home) | Phone number | O |
| PID.19 | SSN | `123456789` (digits only) | O |

### PV1 — Patient Visit

| Field | Name | Value | R/O |
|-------|------|-------|-----|
| PV1.01 | Set ID | `1` | R |
| PV1.02 | Patient Class | `O` (Outpatient) | R |
| PV1.07 | Attending Provider | `NPI^LastName^FirstName` | O |
| PV1.19 | Visit / Encounter Number | Encounter ID (auto-created if empty) | O |

### FT1 — Financial Transaction

Each FT1 segment represents one charge line. Multiple FT1 segments can appear in a single DFT message.

| Field | Name | Value | R/O |
|-------|------|-------|-----|
| FT1.01 | Set ID | Sequential number (1, 2, 3...) | R |
| FT1.04 | Transaction Date | `YYYYMMDD` (service date) | R |
| FT1.05 | Transaction Posting Date | `YYYYMMDD` | O |
| FT1.06 | Transaction Type | `CG` (Charge) | R |
| FT1.07 | Transaction Code | `Code^Description` (e.g., `99213^Office Visit Est`) | R |
| FT1.08 | Units | Number of units (default: 1) | O |
| FT1.10 | Transaction Amount | Fee amount (e.g., `150.00`) | R |
| FT1.16 | Modifier | Procedure modifier (e.g., `25`) | O |
| FT1.19 | Diagnosis Code | ICD-10 code (e.g., `Z00.00`) | O |
| FT1.20 | Performed By | `NPI^LastName^FirstName` | O |

### Sample DFT^P03 Message

```
MSH|^~\&|ECW|ECWFAC|OPENEMR|DE_FACILITY|20260617201233||DFT^P03|00000012012|T|2.3
EVN|P03|20260617201233
PID|1|1|1||Khan^Abraham||19021106|M|||123 Main St^^Westboro^MA^01581||(508)508-5085|||||123456789
PV1|1|O|||||1234567890^Willis^Sam|||||||||||
FT1|1|||20260617|20260617|CG|99213^Office Visit Est|1||150.00||||||25|||Z00.00|1234567890^Willis^Sam
FT1|2|||20260617|20260617|CG|36415^Venipuncture|1||15.00|||||||||Z00.00|1234567890^Willis^Sam
```

---

## 4. OIE Channel: CH-J (MLLP DFT Inbound eCW Receiver)

### Channel Details

| Key | Value |
|-----|-------|
| Channel ID | `ch-j-mllp-dft-inbound-ecw` |
| Channel Name | `CH-J_MLLP_DFT_Inbound_eCW_Receiver` |
| Source | TCP Listener (MLLP) on port **10010** |
| Destination | TCP Sender (MLLP) to OpenEMR on port **6661** |
| Transform | None (pass-through) |

### Source Connector

- **Type:** TCP Listener (MLLP)
- **Host:** `0.0.0.0` (all interfaces)
- **Port:** `10010`
- **MLLP framing:** Start `0x0B`, End `0x1C0D`
- **Processing threads:** 5
- **Response:** Postprocessor (custom ACK built after destination result)

### Source Transformer (Logging Only)

The JavaScript transformer logs segment details for debugging. No transformation is performed — the raw HL7 is forwarded as-is.

1. **MSH:** Log message type, control ID, sending/receiving apps
2. **EVN:** Log event code and timestamp
3. **PID:** Log patient name, pubpid, DOB, sex
4. **PV1:** Log patient class, provider, encounter ID
5. **FT1:** Log each charge line — code, amount, units, modifier, diagnosis; count FT1 lines and sum total charges
6. Store `rawHL7`, `msgCtrlId`, `ft1Count` in `channelMap`

### Destination Connector

- **Type:** TCP Sender (MLLP)
- **Remote Address:** `host.docker.internal` (OpenEMR from within Docker)
- **Remote Port:** `6661`
- **Template:** `${rawHL7}` (raw message from channelMap)
- **Retry count:** 3
- **Send timeout:** 30000ms
- **Response timeout:** 30000ms

### Postprocessor (ACK back to eCW)

The postprocessor builds a custom HL7 ACK to return to the sender:

- Checks destination result status
- If destination returned successfully → `AA` (Accepted)
- If destination errored → `AE` (Application Error)
- Builds ACK with MSH header and MSA segment
- Sets as `Postprocessor` response

### Channel XML Location

```
/Users/apple/Desktop/Archive 4/healthcare_setup/oie/channels/CH-J_MLLP_DFT_Outbound_eCW_Receiver.xml
```

---

## 5. OpenEMR Implementation

### Handler Chain

The inbound DFT processing is handled by the following functions:

| Function | File | Line | Purpose |
|----------|------|------|---------|
| `mllp_dispatch()` | `library/mllp_listener.php` | 375 | Routes DFT^P03 to `receive_hl7_dft()` |
| `receive_hl7_dft()` | `library/mllp_inbound_handlers.inc.php` | 731 | Main DFT handler: parse, match patient, process charges |
| `create_encounter_for_dft()` | `library/mllp_inbound_handlers.inc.php` | 854 | Auto-create encounter if PV1-19 is empty or not found |
| `process_ft1_charge()` | `library/mllp_inbound_handlers.inc.php` | 907 | Extract FT1 fields and insert into `billing` table |
| `extract_pid_demographics()` | `library/mllp_inbound_handlers.inc.php` | 253 | Parse PID segment into structured array |
| `match_patient()` | `interface/orders/receive_hl7_results.inc.php` | 467 | Match patient by pubpid, SSN, name, DOB |

### `receive_hl7_dft()` — Main Handler

**File:** `library/mllp_inbound_handlers.inc.php:731-844`

1. Sets `$GLOBALS['_dft_receiving_in_progress'] = true` (loop prevention — prevents outbound DFT push from firing while processing inbound)
2. Parses HL7 segments via `parse_hl7_segments()`
3. Extracts patient demographics from PID via `extract_pid_demographics()`
4. Matches patient using priority: pubpid (PID-2) → SSN+name+DOB → pid (PID-3)
5. Resolves encounter from PV1-19; auto-creates if not found via `create_encounter_for_dft()`
6. Processes each FT1 segment via `process_ft1_charge()`
7. Logs audit event: `mllp_dft_receive`

### `process_ft1_charge()` — Charge Insertion

**File:** `library/mllp_inbound_handlers.inc.php:907-972`

Extracts the following from each FT1 segment and inserts into the `billing` table:

| FT1 Field | PHP Index | Billing Column | Notes |
|-----------|-----------|----------------|-------|
| FT1-7 | `$ft1[7]` | `code`, `code_text` | Code^Description; fallback to FT1-25 |
| FT1-8 | `$ft1[8]` | `units` | Defaults to 1 if < 1 |
| FT1-10 | `$ft1[10]` | `fee` | Fallback to FT1-11 (extended amount) |
| FT1-16 | `$ft1[16]` | `modifier` | Procedure modifier |
| FT1-19 | `$ft1[19]` | `justify` | Diagnosis code (ICD-10); fallback to FT1-25 |

**Code type detection:**
- Numeric codes (e.g., `99213`) → `CPT4`
- Alpha-prefixed codes (e.g., `J0696`) → `HCPCS`

### Bug Fix: Missing `sex` Key in `$ptarr`

**File:** `library/mllp_inbound_handlers.inc.php:750`

**Problem:** `receive_hl7_dft()` called `match_patient($ptarr)` without including the `'sex'` key in `$ptarr`. The `match_patient()` function (in `receive_hl7_results.inc.php:486`) accesses `$ptarr['sex']`, causing a PHP 8.x `Undefined array key "sex"` exception that crashed DFT processing.

**Fix:** Added `'sex'` to the `$ptarr` array:

```php
// Before (broken):
$ptarr = [
    'ss'    => $patient['ss'],
    'fname' => $patient['fname'],
    'lname' => $patient['lname'],
    'DOB'   => $patient['DOB'],
];

// After (fixed):
$ptarr = [
    'ss'    => $patient['ss'],
    'fname' => $patient['fname'],
    'lname' => $patient['lname'],
    'DOB'   => $patient['DOB'],
    'sex'   => $patient['sex'],
];
```

### Loop Prevention

When OpenEMR receives an inbound DFT, it sets `$GLOBALS['_dft_receiving_in_progress'] = true`. The outbound DFT push code (`dft_push_listener.php`) checks this flag and skips sending a DFT back to eCW if an inbound DFT is being processed. This prevents infinite message loops.

---

## 6. Patient Matching

OpenEMR matches the incoming patient using a multi-step priority:

| Priority | Method | Field | Description |
|----------|--------|-------|-------------|
| 1 | pubpid | PID-2 | eCW Account Number → `patient_data.pubpid` |
| 2 | SSN + Name + DOB | PID-19, PID-5, PID-7 | `match_patient()` in `receive_hl7_results.inc.php` |
| 3 | Internal PID | PID-3 | Direct `patient_data.pid` lookup |

If no patient is found by any method, the handler returns an error: `DFT: Cannot find matching patient`.

---

## 7. Infrastructure

### Ports

| Port | Service | Direction |
|------|---------|-----------|
| **10010** | OIE CH-J Channel (MLLP Listener) | eCW → OIE |
| **6661** | OpenEMR MLLP Listener | OIE → OpenEMR |
| **10009** | OIE CH-I Channel (reserved for outbound DFT) | OpenEMR → eCW |

### Docker Compose Port Mapping

Ports 10009 and 10010 are mapped in the OIE service in `docker-compose.yml`:

```yaml
- "10009:10009"  # CH-I: OpenEMR DFT outbound to eCW (DFT^P03)
- "10010:10010"  # CH-J: eCW DFT inbound to OpenEMR (DFT^P03)
```

### Servers

| Server | Host | Role |
|--------|------|------|
| Dev OIE | `localhost:10010` | Mirth Connect OIE (CH-J listener) |
| Dev OpenEMR | `host.docker.internal:6661` | MLLP Listener (from OIE container, local dev) |
| Production OIE | `195.26.240.104:8443` | OIE admin / CH-J deployed here |
| Production OpenEMR | `dev-openemr.doctorsexpress.ky:6661` | Production MLLP listener (CH-J destination) |

---

## 8. Testing

### Test Script

A local Python test script simulates eCW sending a DFT^P03 with billing charges:

**Location:** `docker/development-easy/test_ecw_dft_sender.py`

```bash
# Send to OIE (full flow: Script -> OIE CH-J -> OpenEMR)
python3 test_ecw_dft_sender.py --host localhost --port 10010

# Send directly to OpenEMR MLLP listener (skip OIE)
python3 test_ecw_dft_sender.py --host localhost --port 6661

# Custom patient (must exist in OpenEMR):
python3 test_ecw_dft_sender.py --host localhost --port 10010 \
    --pubpid 1 --name "Khan^Abraham" --dob 19021106 --sex M --ssn 123456789

# Custom charges:
python3 test_ecw_dft_sender.py --host localhost --port 10010 \
    --charges "99214^Office Visit Est|200.00|1|25|Z00.00" \
    --charges "85025^CBC w/Diff|35.00|1||Z01.89"

# Specify encounter and provider:
python3 test_ecw_dft_sender.py --host localhost --port 10010 \
    --encounter 12345 --provider "1234567890^Willis^Sam"
```

### CLI Arguments

| Argument | Default | Description |
|----------|---------|-------------|
| `--host` | `localhost` | Target host |
| `--port` | `10010` | Target port (10010 for OIE, 6661 for direct) |
| `--pubpid` | `42` | eCW Account Number / pubpid (PID-2) |
| `--pid` | same as pubpid | Patient internal ID (PID-3) |
| `--name` | `Doe^Jane^M` | Patient name Last^First^MI |
| `--dob` | `19670502` | Date of birth YYYYMMDD |
| `--sex` | `F` | Sex (M/F/U) |
| `--ssn` | `123456789` | SSN digits only |
| `--encounter` | (empty) | Encounter ID for PV1-19 (auto-created if empty) |
| `--provider` | `1234567890^Willis^Sam` | Provider NPI^Last^First |
| `--charges` | 99213 + 36415 | Repeatable charge lines: `code^desc\|amount\|units\|modifier\|dx` |

### Default Charges

When no `--charges` are specified, the script sends 2 FT1 lines:

| # | Code | Description | Amount | Modifier | Diagnosis |
|---|------|-------------|--------|----------|-----------|
| 1 | 99213 | Office Visit Est | $150.00 | 25 | Z00.00 |
| 2 | 36415 | Venipuncture | $15.00 | | Z00.00 |

### Test Patient

The patient must exist in OpenEMR for matching to succeed. Use an existing patient:

| Field | Value |
|-------|-------|
| Name | Khan, Abraham |
| pubpid | `1` |
| DOB | 1902-11-06 |
| Sex | Male |
| SSN | 123-45-6789 |

---

## 9. Test Results

### Test 3: Production End-to-End — Live eCW → OIE → OpenEMR (July 24, 2026) ✅

Full pipeline tested using live eCW system at `dev-openemr.doctorsexpress.ky`.

**Test Patient:**

| Field | Value |
|-------|-------|
| Name | TESTECW, TESTECW2 |
| eCW Account No. (pubpid) | `56116` |
| DOB | 01/01/2001 |
| Sex | Male |

**Trigger:** Locked progress note in eCW for appointment on 07/24/2026
(Provider: Philip Buys | Facility: Cayman Brain & Spine | CPT: 10006 | ICD: Z00.00)

**eCW OUTBOUND DFT Dashboard:** Status = **Success** ✅

**Raw DFT^P03 Message sent by eCW:**
```
MSH|^~\&|ECW|ECW|ECW|ECW|20260724061000||DFT^P03|6|P|2.4
EVN|DFT^P03|20260724061000
PID|1|56116|786786|56116|TESTECW^TESTECW2^||20010101|M|||NEW BAKER Street^^Newyork^AE^12345|0|5646456566|^1234678956||||233333333|
PV1|1|O|19^Cayman Brain & Spine|||1234567893^Buys^Philip^W|||||||||||257394|1||||
GT1|1|56116|Testecw^Testecw2^||NEW BAKER Street^^Newyork^AE^12345|5646456566||20010101|M|1|233333333|
FT1|1||320079|20260724|20260724|CG|10006|||1.00|||||19^Cayman Brain & Spine||~~~|1234567893^Buys^Philip^W|||||10006|--
DG1|1|Z00.00^Adult general medical examination^I10|||
```

**OIE CH-J Logs:**
```
[CH-J][DFT] INBOUND DFT FROM eCW
[CH-J][MSH] Type: DFT^P03 | CtrlID: 6 | From: ECW/ECW | To: ECW/ECW
[CH-J][EVN] Code: DFT^P03 | Time: 20260724061000
[CH-J][PID] Name: TESTECW^TESTECW2^ | PID-2(pubpid): 56116 | PID-3(extID): 786786 | DOB: 20010101 | Sex: M
[CH-J][PV1] Class: O | Provider: 1234567893^Buys^Philip^W | Encounter: 257394
[CH-J][FT1] #1 | Date: 20260724 | Code: 10006 | Amount: $1.00 | Units: 1
[CH-J][DFT] Total FT1 lines: 1 | Total charges: $1.00
[CH-J] Forwarding to OpenEMR MLLP listener (dev-openemr.doctorsexpress.ky:6661)
[CH-J][POST] DFT^P03 | CtrlID: 6 | FT1s: 1 | DestStatus: SENT | ACK: AA
```

**OpenEMR Result:**
- ACK AA returned ✅
- Encounter **auto-created** (reason: `HL7 DFT Charge`) ✅
- CPT **10006** visible in OpenEMR **Fee Sheet** ✅

**Outcome:** Complete end-to-end success. Live eCW → OIE CH-J → OpenEMR MLLP → billing table → Fee Sheet.

---

### Test 1: Via OIE CH-J (June 17, 2026 — 15:12 UTC)

Sent DFT^P03 with 2 charges for patient Abraham Khan through OIE channel CH-J.

**Command:**
```bash
python3 test_ecw_dft_sender.py --host localhost --port 10010 \
    --pubpid 1 --name "Khan^Abraham" --dob 19021106 --sex M --ssn 123456789
```

**OIE Logs:**
```
[CH-J][DFT] INBOUND DFT FROM eCW
[CH-J][MSH] Type: DFT^P03 | CtrlID: 00000012012 | From: ECW/ECWFAC | To: OPENEMR/DE_FACILITY
[CH-J][EVN] Code: P03 | Time: 20260617201233
[CH-J][PID] Name: Khan^Abraham | PID-2(pubpid): 1 | PID-3(extID): 1 | DOB: 19021106 | Sex: M
[CH-J][PV1] Class: O | Provider: 1234567890^Willis^Sam | Encounter:
[CH-J][FT1] #1 | Date: 20260617 | Code: 99213^Office Visit Est | Amount: $150.00 | Units: 1 | Mod: 25 | Dx: Z00.00
[CH-J][FT1] #2 | Date: 20260617 | Code: 36415^Venipuncture | Amount: $15.00 | Units: 1 | Mod:  | Dx: Z00.00
[CH-J][DFT] Total FT1 lines: 2 | Total charges: $165.00
[CH-J] Forwarding to OpenEMR MLLP listener (host.docker.internal:6661)
```

**OpenEMR Audit Log:**
```
DFT^P03 received - Patient=1, Encounter=54, Charges=2
```

**Billing Table (after test):**

| id | encounter | code_type | code | code_text | pid | fee | units | modifier | justify |
|----|-----------|-----------|------|-----------|-----|-----|-------|----------|---------|
| 5 | 54 | CPT4 | 99213 | Office Visit Est | 1 | 150.00 | 1 | 25 | Z00.00: |
| 6 | 54 | CPT4 | 36415 | Venipuncture | 1 | 15.00 | 1 | | Z00.00: |

**Outcome:** Both charges appeared in OpenEMR under patient Abraham Khan → Encounter 54 → Fee Sheet.

### Test 2: Direct to OpenEMR (June 17, 2026 — 15:11 UTC)

Sent DFT^P03 directly to OpenEMR MLLP listener (bypassing OIE) to verify ACK response.

**Command:**
```bash
python3 test_ecw_dft_sender.py --host localhost --port 6661 \
    --pubpid 42 --name "Doe^Jane^M" --dob 19670502 --sex F
```

**Result:**
```
MSH|^~\&|OPENEMR|DE_FACILITY|ECW|ECWFAC|20260617151132||ACK|ACK20260617151132|T|2.3
MSA|AE|00000422011|DFT: Cannot find matching patient (Doe, Jane)
```

This correctly returned AE because patient "Doe, Jane" with pubpid=42 does not exist in the dev database. Confirms the handler works — patient matching is functioning, ACK is properly returned.

---

## 10. Scenarios

### Scenario A: Normal Flow (eCW → OIE → OpenEMR)

This is the production flow. eCW sends DFT^P03 to OIE, OIE forwards to OpenEMR.

- **Trigger:** Charge posted in eCW
- **Path:** eCW → OIE port 10010 → OpenEMR port 6661
- **Message type:** DFT^P03 (pass-through, no transformation)
- **Result:** Charges inserted into `billing` table, ACK AA returned to eCW

### Scenario B: Direct to OpenEMR (bypass OIE)

For testing or fallback. Send DFT^P03 directly to OpenEMR's MLLP listener.

- **Trigger:** Manual test script targeting port 6661
- **Path:** Script → OpenEMR port 6661 (direct)
- **Result:** Charges inserted, ACK AA returned directly

### Scenario C: Patient Not Found

If the pubpid/SSN/name/DOB don't match any patient in OpenEMR:

- OpenEMR returns ACK **AE** with message `DFT: Cannot find matching patient (LastName, FirstName)`
- No billing entries are created
- **Fix:** Ensure the patient exists in OpenEMR with matching pubpid, or send an ADT message first to create the patient

### Scenario D: Encounter Not Found (Auto-Create)

If PV1-19 contains an encounter ID that doesn't exist, or PV1-19 is empty:

- `create_encounter_for_dft()` auto-creates a new encounter
- Encounter reason is set to `HL7 DFT Charge`
- Charges are posted to the new encounter
- **Note:** The encounter is registered in both `form_encounter` and `forms` tables

### Scenario E: Provider Not Found

If the NPI in PV1-7 doesn't match any user in the `users` table:

- `provider_id` defaults to `0`
- Charges are still inserted into billing with `provider_id = 0`
- **Fix:** Ensure provider exists in OpenEMR with matching NPI

### Scenario F: Loop Prevention

When an inbound DFT is being processed:

- `$GLOBALS['_dft_receiving_in_progress']` is set to `true`
- The outbound DFT push (`dft_push_listener.php`) checks this flag
- Outbound push is skipped, preventing eCW ↔ OpenEMR infinite loops

### Scenario G: OIE Channel Down

If OIE CH-J channel is not started:

- Connection to port 10010 is **refused**
- eCW will show the message as failed
- **Fix:** Deploy and start CH-J channel in OIE admin (https://localhost:8443)

### Scenario H: OpenEMR MLLP Listener Down

If OpenEMR's MLLP listener on port 6661 is not running:

- OIE successfully receives the DFT on port 10010
- OIE fails to forward to OpenEMR (connection timeout/refused on 6661)
- OIE postprocessor returns **AE** to eCW
- **Fix:** Start the MLLP listener: `docker exec -d <container> php /var/www/localhost/htdocs/openemr/library/mllp_listener.php`

---

## 11. Troubleshooting

### Charges not appearing in OpenEMR

1. **Check MLLP listener is running:**
   ```bash
   docker exec development-easy-openemr-1 ps aux | grep mllp_listener
   ```

2. **Check patient exists:** The pubpid in PID-2 must match `patient_data.pubpid` in OpenEMR.

3. **Check OIE channel logs:** Look for `[CH-J]` prefixed entries:
   ```bash
   docker logs oie 2>&1 | grep "\[CH-J\]" | tail -20
   ```

4. **Check OpenEMR audit log:**
   ```sql
   SELECT date, event, comments FROM log
   WHERE event LIKE 'mllp_dft%' ORDER BY date DESC LIMIT 5;
   ```

5. **Check billing table directly:**
   ```sql
   SELECT id, date, encounter, code_type, code, code_text, pid, fee, units, modifier, justify
   FROM billing ORDER BY id DESC LIMIT 10;
   ```

### Common Errors

| Symptom | Cause | Fix |
|---------|-------|-----|
| `Undefined array key "sex"` | `$ptarr` missing `'sex'` key | Deploy fix: add `'sex' => $patient['sex']` to `$ptarr` in `receive_hl7_dft()` |
| `Cannot find matching patient` | Patient doesn't exist in OpenEMR | Create patient first (via ADT or UI) with matching pubpid |
| Connection refused on 10010 | OIE CH-J channel not started | Deploy/start CH-J in OIE admin |
| Connection refused on 6661 | MLLP listener not running | Start listener in OpenEMR container |
| `No response received` from test script | OIE ACK relay timing | Normal — check OIE logs and billing table to confirm processing |
| Charges inserted with `provider_id = 0` | Provider NPI not in `users` table | Add provider with matching NPI in OpenEMR |
| Charges inserted with `fee = 0` | Fee not in FT1-10 | Check FT1 field alignment — fee must be at field index 10 |

---

## 12. Files Modified/Created

| File | Action | Description |
|------|--------|-------------|
| `docker-compose.yml` | Modified | Added port mappings 10009, 10010 |
| `oie/channels/CH-J_MLLP_DFT_Inbound_eCW_Receiver.xml` | **Created** | OIE channel: MLLP listener on 10010 → forward to 6661 |
| `docker/development-easy/test_ecw_dft_sender.py` | **Created** | Test sender script for DFT^P03 |
| `library/mllp_inbound_handlers.inc.php` | Modified | Bug fix: added `'sex'` key to `$ptarr` in `receive_hl7_dft()` |

---

## 13. Related Documentation

| Document | Description |
|----------|-------------|
| [DFT_PUSH_AND_TEMPLATE_ENGINE_EXTENSION.md](./DFT_PUSH_AND_TEMPLATE_ENGINE_EXTENSION.md) | Outbound DFT push (OpenEMR → eCW) |
| [ECW_ADT_Inbound.md](./ECW_ADT_Inbound.md) | Inbound ADT patient registration (eCW → OpenEMR) |
| [ECW_SIU_Inbound.md](./ECW_SIU_Inbound.md) | Inbound SIU appointment scheduling (eCW → OpenEMR) |
| [MLLP_INBOUND_LISTENER.md](./MLLP_INBOUND_LISTENER.md) | MLLP listener daemon implementation |

---

## 14. Commits & PRs

| PR | Description |
|----|-------------|
| (pending) | feat: bidirectional DFT integration with eCW via OIE |

**Branch:** `feat/bidirectional-siu-ecw`
