# eCW ADT inbound Integration (OpenEMR -> OIE -> eCW)

> **Last updated:** July 29, 2026
> **Status:** Working ✅ — ADT^A04 and ADT^A08 confirmed with real eCW, A08 duplicate patient bug fixed (PID-3 mismatch).

## Overview

This document covers the **ADT inbound** interface — automatic HL7 ADT message generation and transmission from OpenEMR to eClinicalWorks (eCW) via OIE (Mirth Connect 4.5.2). When a patient is created or updated in OpenEMR, an ADT HL7 message is generated and pushed through MLLP to OIE, which forwards it to eCW.

**Reference Spec**: eCW HL7 ADT Inbound Specifications (Jul 2025)

### Supported Message Types

| Event Type | Trigger | eCW Action |
|------------|---------|------------|
| `ADT^A04` | Patient created in OpenEMR | Register new patient in eCW |
| `ADT^A08` | Patient updated in OpenEMR | Update patient demographics in eCW |
| `ADT^A28` | (Alternate for A04) | Register new patient (alternate) |
| `ADT^A31` | (Alternate for A08) | Update patient (alternate) |

---

## Data Flow

### Architecture

```
OpenEMR (Docker)              OIE (Docker)                    eCW / Test Receiver
+------------------+          +------------------+            +------------------+
|  Patient Create  |  MLLP    |  CH-F Channel    |   MLLP    |                  |
|  or Update       |--------->|  Source: :10005   |---------->|  eCW ADT Inbound |
|                  |          |  Dest: :10006*    |           |  (port 10005)    |
|  Port: internal  |          |                  |<----------|  ACK Response    |
+------------------+          +------------------+            +------------------+

* Destination port 10006 is for local testing with dummy receiver.
  Production destination: 10.7.106.3:10005 (real eCW server)
```

### Step-by-Step Flow

1. **User creates or updates a patient** via OpenEMR UI or API
2. `PatientService` dispatches `PatientCreatedEvent` (A04) or `PatientUpdatedEvent` (A08)
3. **ADT push listener** catches the event (`adt_push_on_patient_created()` / `adt_push_on_patient_updated()`)
4. **Guard checks**: `adt_push_enabled`? Valid `adt_push_provider_id`? Valid pid? Not an inbound re-push?
5. `gen_hl7_adt()` builds the HL7 message — first tries **database template**, falls back to **hardcoded generator**
6. `send_hl7_order()` transmits via **MLLP TCP** to the procedure provider endpoint (host.docker.internal:10005)
7. **OIE CH-F channel** receives on port 10005, logs all segments, forwards to eCW (or test receiver)
8. **eCW** (or test receiver) processes the message and returns an HL7 ACK

### Detailed Code Flow

```
PatientService::insert() / update()
  |-- dispatches PatientCreatedEvent / PatientUpdatedEvent
       |
       v
  adt_push_on_patient_created/updated()          [library/adt_push_listener.php]
       |
       v
  gen_hl7_adt($pid, $ppid, 'A04'/'A08', $out)   [interface/orders/gen_hl7_adt.inc.php]
       |-- Tries: load_hl7_template('ADT^A04')   [library/hl7_template_engine.inc.php]
       |-- If template found: build_adt_placeholders() -> resolve_hl7_template()
       |-- If no template: hardcoded fallback generator
       |
       v
  send_hl7_order($ppid, $hl7, 'adt_patient_push') [interface/orders/gen_hl7_order.inc.php]
       |
       v
  MLLP TCP --> host.docker.internal:10005 (OIE CH-F)
       |
       v
  OIE CH-F --> host.docker.internal:10006 (dummy receiver) or 10.7.106.3:10005 (eCW live)
```

---

## HL7 Message Format (eCW ADT Inbound Spec Aligned)

### Complete Message Example (All Fields Populated)

```
MSH|^~\&|OPENEMR|DE_FACILITY|ECW||20260616145311||ADT^A04|00000271453|T|2.4
EVN|A04|20260616145311
PID|1|27|27||Ripley^Ellen^L||19700720|F||White|426 Nostromo Drive^^Gateway Station^NY^10001||5554267890^ripley@weyland.corp|5554260001|English|single|||111223333|||Not Hispanic or Latino
PV1|1|||||||0000000000^Urgent Care^Provider^||
```

### ADT^A08 Example (Update — Same Format, Different Event Type)

```
MSH|^~\&|OPENEMR|DE_FACILITY|ECW||20260616145317||ADT^A08|00000271453|T|2.4
EVN|A08|20260616145317
PID|1|27|27||Ripley^Ellen^L||19700720|F||White|1 Acheron Lane^^Hadley Hope^LV^42600||5559990000^ripley@weyland.corp|5554260001|English|single|||111223333|||Not Hispanic or Latino
PV1|1|||||||0000000000^Urgent Care^Provider^||
```

### Minimal Message Example (Only Required Fields)

```
MSH|^~\&|OPENEMR|DE_FACILITY|ECW||20260616145314||ADT^A04|00000281453|T|2.4
EVN|A04|20260616145314
PID|1|28|28||Patient^Minimal^||20000615|M|||^^^^||8001112222|||||||||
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

| Field | Position | eCW Spec | Required | Max Len | Our Value | Notes |
|-------|----------|----------|----------|---------|-----------|-------|
| Field Separator | MSH.00 | `\|` | R | 1 | `\|` | Always pipe |
| Encoding Characters | MSH.01 | `^~\&` | R | 4 | `^~\&` | Standard HL7 |
| Sending Application | MSH.02 | Vendor code | R | 15 | `OPENEMR` | From procedure_providers.send_app_id |
| Sending Facility | MSH.03 | Site/practice | R | 20 | `DE_FACILITY` | From procedure_providers.send_fac_id |
| Receiving Application | MSH.04 | `ECW` | O | 15 | `ECW` | From procedure_providers.recv_app_id |
| Receiving Facility | MSH.05 | | O | 20 | (empty) | From procedure_providers.recv_fac_id |
| Date/Time | MSH.06 | YYYYMMDDHHmmss | R | 26 | `20260616145311` | Current timestamp |
| Security | MSH.07 | Not supported | N | - | (empty) | eCW ignores this field |
| Message Type | MSH.08 | ADT^A04/A08 | R | 7 | `ADT^A04` | Event type |
| Message Control ID | MSH.09 | Unique ID | R | 20 | `00000271453` | Max 11 chars, pid+time |
| Processing ID | MSH.10 | P/T/D | R | 3 | `T` | T=Test, P=Production |
| Version ID | MSH.11 | 2.3/2.4/2.5 | R | 8 | `2.4` | eCW supports 2.3-2.5 |

### EVN - Event Type

| Field | Position | Required | Our Value | Notes |
|-------|----------|----------|-----------|-------|
| Event Type Code | EVN.01 | R | `A04` or `A08` | Matches MSH.08 trigger |
| Recorded Date/Time | EVN.02 | R | `20260616145311` | Same as MSH.06 |

### PID - Patient Identification

| Field | Position | eCW Spec | Required | Max Len | Our Value | Notes |
|-------|----------|----------|----------|---------|-----------|-------|
| Set ID | PID.01 | 1 | O | 4 | `1` | Always 1 |
| eCW Account Number | PID.02 | eCW MRN | **R** | 20 | `27` (pubpid) | **How eCW identifies the patient** |
| External Patient ID | PID.03 | Vendor MRN | **R** | 30 | `27` (pid) | Our OpenEMR internal ID |
| Alternate ID | PID.04 | | N | - | (empty) | Not supported |
| Patient Name | PID.05 | Last^First^MI | **R** | 48 | `Ripley^Ellen^L` | Always 3 components |
| Mother's Maiden | PID.06 | | N | - | (empty) | Not supported |
| Date of Birth | PID.07 | YYYYMMDD | O | 26 | `19700720` | 8-digit date |
| Sex | PID.08 | F/M/U | O | 1 | `F` | hl7Sex() converts |
| Patient Alias | PID.09 | | N | - | (empty) | Not supported |
| Race | PID.10 | Race text | O | 50 | `White` | From patient_data.race |
| Address | PID.11 | Addr1^^City^State^ZIP | O | 250 | `426 Nostromo Drive^^Gateway Station^NY^10001` | 5 components |
| County Code | PID.12 | | N | - | (empty) | Not supported |
| Phone + Email | PID.13 | Phone^Email | O | 30+255 | `5554267890^ripley@weyland.corp` | **Phone: 10 digits only, no formatting** |
| Phone Business | PID.14 | Phone | O | 30 | `5554260001` | **10 digits only** |
| Primary Language | PID.15 | Language text | O | 60 | `English` | From patient_data.language |
| Marital Status | PID.16 | Status text | O | 250 | `single` | From patient_data.status |
| Religion | PID.17 | | N | - | (empty) | Not supported |
| Account Number | PID.18 | | N | - | (empty) | Not used |
| SSN | PID.19 | 9 digits | O | 30 | `111223333` | **Digits only, no dashes** |
| Driver's License | PID.20 | | N | - | (empty) | Not supported |
| Mother's Identifier | PID.21 | | N | - | (empty) | Not supported |
| Ethnicity | PID.22 | Ethnicity text | O | 250 | `Not Hispanic or Latino` | From patient_data.ethnicity |

### PV1 - Patient Visit

| Field | Position | eCW Spec | Required | Our Value | Notes |
|-------|----------|----------|----------|-----------|-------|
| Set ID | PV1.01 | 1 | O | `1` | Always 1 |
| Patient Class | PV1.02 | Not supported | N | (empty) | **eCW says "Not supported"** |
| Location | PV1.03 | Code^Desc | O | (empty) | Optional, not sent |
| Admission Type | PV1.04 | Not supported | N | (empty) | |
| Preadmit Number | PV1.05 | Not supported | N | (empty) | |
| Prior Location | PV1.06 | Not supported | N | (empty) | |
| Attending Provider | PV1.07 | NPI^Last^First^MI | O | `0000000000^Urgent Care^Provider^` | From patient_data.providerID JOIN users |
| Referring Provider | PV1.08 | NPI^Last^First^MI | O | (empty or populated) | From patient_data.ref_providerID JOIN users |
| Rendering Provider | PV1.09 | NPI^Last^First^MI | O | (empty) | Not currently populated |

**Provider format**: When a provider is assigned, outputs `NPI^LastName^FirstName^MiddleName`. When no provider is assigned, the field is completely empty (not `^^^`).

---

### IN1 - Insurance (Aug 3, 2026)

One IN1 per insurance with a payer assigned, renumbered contiguously in `primary → secondary → tertiary`
order (IN1-1 is eCW's insurance *priority*, so a self-pay primary is skipped and the next tier becomes `1`).

| Field | Position | eCW Spec | Required | Our Value | Notes |
|-------|----------|----------|----------|-----------|-------|
| Sequence Number | IN1.01 | 1, 2, 3 | **R** | `1`..`n` | Insurance priority, contiguous |
| Insurance Plan ID | IN1.02 | Not supported | N | (empty) | |
| Insurance Company ID | IN1.03 | Insurance mnemonic (external insurance ID) | **R** | `insurance_companies.cms_id` → `x12_receiver_id` → internal `id` | See "Payer ID mapping" below |
| Company Name | IN1.04 | Name of the insurance company | **R** | `insurance_companies.name` | |
| Company Address | IN1.05 | `Addr1^Addr2^City^State^ZIP` | O | From `addresses` | |
| Company Phone | IN1.07 | Digits only | O | From `phone_numbers` | |
| Group Number | IN1.08 | Group number | O | `insurance_data.group_number` | |
| Group Name | IN1.09 | Group name | O | `insurance_data.plan_name` | |
| Plan Effective Date | IN1.12 | `YYYYMMDD` | O | `insurance_data.date` | |
| Plan Expiration Date | IN1.13 | `YYYYMMDD` | O | `insurance_data.date_end` | |
| Plan Type | IN1.15 | Plan type / source of payment code | O | eCW code (`CI`, `HM`, `WC`, ...) | Mapped by `adt_in1_plan_type_code()`; blank when not expressible |
| Name of Insured | IN1.16 | `Last^First^MI` | **R** | `subscriber_*`, **falling back to the patient's own name** | eCW discards the whole IN1 when this is blank |
| Insured's Relationship | IN1.17 | Numeric code (Appendix 2.3) | **R** | `1` self, `2` spouse, `3` child, `18` parent, `99` other | `hl7RelationCode()` |
| Insured's DOB | IN1.18 | `YYYYMMDD` | O | `subscriber_DOB` | |
| Insured's Address | IN1.19 | `Addr1^Addr2^City^State^ZIP` | O | `subscriber_street/city/state/postal_code` | |
| Assignment of Benefits | IN1.20 | `Y`/`N` | O | From `accept_assignment` | |
| Coordination of Benefits | IN1.21 | Sequence number | O | Same as IN1-1 | |
| Policy Number | IN1.36 | Subscriber number | **R** | `insurance_data.policy_number` | **eCW discards the IN1 when blank** |
| Insured's Sex | IN1.43 | `M`/`F`/`U` | O | `subscriber_sex` | |

**Why insurance shows as `Insurance (0)` in eCW**: eCW validates IN1-03, IN1-04, IN1-16, IN1-17 and IN1-36
and silently drops the segment when a required field is empty — the ADT itself still ACKs as a success, so the
only symptom is missing insurance on the eCW side. The two fields OpenEMR most often leaves blank are
**IN1-16** (OpenEMR stores no subscriber name on "self" policies — now backfilled from the patient name) and
**IN1-36** (no policy number entered — this is *data*, it cannot be synthesized). When a required field is
still empty at send time, `adt_in1_warn_missing_required()` logs a warning naming the field and the payer.

**Payer ID mapping**: IN1-03 must carry the payer id *eCW* knows, not OpenEMR's internal
`insurance_companies.id`. Record eCW's insurance id in the insurance company's **CMS ID** field
(Admin → Practice → Insurance Companies); the builders prefer `cms_id`, then `x12_receiver_id`, and only fall
back to the internal id so this required field is never empty.

**Plan type code sets do not match**: OpenEMR's `insurance_data.policy_type` holds 837p Medicare
secondary-payer codes (`''`, `12`..`47`), *not* eCW plan types (`CI`, `HM`, `PP`, ...). IN1-15 is mapped
through `adt_in1_plan_type_code()` and left blank when there is no equivalent.

---

## Patient Identification Strategy (PID-2 / PID-3)

This is critical for understanding how eCW matches patients between systems.

### Current Mapping

| Field | What We Send | OpenEMR Source | Purpose |
|-------|-------------|----------------|---------|
| PID-2 | `pubpid` | patient_data.pubpid | **eCW uses this as their patient MRN** |
| PID-3 | `pid` | patient_data.pid | **eCW stores this as our vendor MRN** |

### How eCW Identifies Patients

**On ADT^A04 (New Patient)**:
1. eCW receives PID-2 value (e.g., `27`)
2. eCW creates a new patient record with this as their account number
3. PID-3 (`27`) is stored as the external/vendor MRN for cross-reference

**On ADT^A08 (Update)**:
1. eCW receives PID-2 value (e.g., `27`)
2. eCW looks up the patient by this account number
3. If found, updates the demographics with data from the message
4. If not found, may reject or create new (depends on eCW configuration)

### Bidirectional Mapping (Now Operational)

The inbound ADT channel (CH-H) is now built and live as of July 16, 2026. The full bidirectional demographic sync between eCW and OpenEMR is operational. The expected cross-MRN flow is:

```
Initial A04 outbound:   PID|1|27|27||...        (pubpid=pid, no eCW MRN yet)
eCW responds (inbound): PID|1|50001|27||...     (eCW assigns their MRN 50001, stored in pubpid)
Future A08 outbound:    PID|1|50001|27||...     (eCW matches on their MRN 50001)
```

**Note**: We do NOT send UUIDs in ADT messages. HL7 ADT uses numeric MRN identifiers. UUIDs are OpenEMR-internal only.

See [ECW_ADT_Outbound.md](./ECW_ADT_Outbound.md) for the CH-H implementation details and test results.

---

## Files Modified/Created

### Core Files

#### 1. `interface/orders/gen_hl7_adt.inc.php` (MODIFIED - Major Rewrite)

The HL7 ADT message generator, aligned with eCW ADT Inbound spec.

**Key function**: `gen_hl7_adt($pid, $ppid, $event_type, &$out)`
- Expanded SQL query with JOINs to `users` table for attending + referring provider info
- First tries database template via `load_hl7_template()`, then falls back to hardcoded generator
- Both paths produce identical eCW-compliant output

**Helper functions added**:
- `hl7SSNRaw($s)` — Strips SSN to 9 digits only (eCW format: `999999999` not `999-99-9999`)
- `hl7PhoneDigits($s)` — Strips phone to 10 digits only (eCW format: `5085085085` not `(508)508-5085`). Handles 11-digit numbers with leading `1` country code.
- `hl7Provider($pdrow, $prefix)` — Formats provider as `NPI^Last^First^MI` or returns empty string when no provider assigned

**SQL query** (expanded from original):
```sql
SELECT pd.pid, pd.pubpid, pd.fname, pd.lname, pd.mname, pd.DOB, pd.ss,
       pd.phone_home, pd.phone_biz, pd.sex, pd.street, pd.city, pd.state, pd.postal_code,
       pd.race, pd.ethnicity, pd.email, pd.language, pd.status,
       pd.providerID, pd.ref_providerID,
       u_att.npi AS att_npi, u_att.lname AS att_lname, u_att.fname AS att_fname, u_att.mname AS att_mname,
       u_ref.npi AS ref_npi, u_ref.lname AS ref_lname, u_ref.fname AS ref_fname, u_ref.mname AS ref_mname
FROM patient_data pd
LEFT JOIN users u_att ON u_att.id = pd.providerID
LEFT JOIN users u_ref ON u_ref.id = pd.ref_providerID
WHERE pd.pid = ?
```

**Changes from original version**:
- MSH-8 (Security): Now empty (was potentially populated). eCW says "Not supported"
- MSH-12 (Version): Changed from `2.3` to `2.4`
- PID-5: Always 3 components `Last^First^MI` (was 2 components)
- PID-10: Added race
- PID-13: Phone as 10 digits only + email component (`5554267890^email@test.com`)
- PID-14: Phone business as 10 digits only
- PID-15: Added language
- PID-16: Added marital status
- PID-19: SSN as 9 digits only (no dashes)
- PID-22: Added ethnicity
- PV1-2: Empty (was `O`). eCW says "Not supported"
- PV1-7: Added attending provider `NPI^Last^First^MI` (was empty)
- PV1-8: Added referring provider `NPI^Last^First^MI` (was empty)

#### 2. `library/adt_push_listener.php` (MODIFIED - Bug Fix)

Event listener for patient create/update events.

**Bug fixed**: `PatientUpdatedEvent::getNewPatientData()` returns `[0 => [...]]` (ProcessingResult format) when called from the UUID-based `PatientService::update()` method, but returns a flat array from `databaseUpdate()`. The listener now handles both formats:

```php
$newData = $event->getNewPatientData();
if (isset($newData[0]) && is_array($newData[0])) {
    $newData = $newData[0];  // Unwrap ProcessingResult array
}
$pid = $newData['pid'] ?? 0;
```

Without this fix, ADT^A08 (update) messages silently fail because `$newData['pid']` is null.

#### 3. `library/hl7_template_engine.inc.php` (MODIFIED - New Placeholders)

Added new placeholders in `build_adt_placeholders()` for eCW spec compliance:

**New patient placeholders**:
| Placeholder | Description | Format |
|-------------|-------------|--------|
| `{patient.phone_home_raw}` | Home phone digits only | `5554267890` |
| `{patient.phone_biz_raw}` | Business phone digits only | `5554260001` |
| `{patient.phone_email}` | Composite phone^email | `5554267890^email@test.com` (no trailing `^` when no email) |
| `{patient.ss_raw}` | SSN digits only | `111223333` |
| `{patient.email}` | Email address | `ripley@weyland.corp` |
| `{patient.race}` | Race | `White` |
| `{patient.ethnicity}` | Ethnicity | `Not Hispanic or Latino` |
| `{patient.language}` | Primary language | `English` |
| `{patient.marital_status}` | Marital status | `single` |

**New provider placeholders**:
| Placeholder | Description | Format |
|-------------|-------------|--------|
| `{provider.att_npi}` | Attending NPI | `1234567890` |
| `{provider.att_lname}` | Attending last name | `Willis` |
| `{provider.att_fname}` | Attending first name | `Sam` |
| `{provider.att_mname}` | Attending middle name | `M` |
| `{provider.att_full}` | **Composite attending** | `1234567890^Willis^Sam^M` or empty |
| `{provider.ref_npi}` | Referring NPI | |
| `{provider.ref_lname}` | Referring last name | |
| `{provider.ref_fname}` | Referring first name | |
| `{provider.ref_mname}` | Referring middle name | |
| `{provider.ref_full}` | **Composite referring** | `NPI^Last^First^MI` or empty |

The `{provider.att_full}` and `{provider.ref_full}` composite placeholders are critical — they return a properly formatted provider string when a provider is assigned, or an empty string when not. This prevents the `^^^` problem that occurred when individual placeholder tokens with hardcoded `^` separators were used.

#### 4. `library/globals.inc.php` (MODIFIED - Previously)

Global settings in Admin > Globals > Connectors:

| Setting | Type | Default | Description |
|---------|------|---------|-------------|
| `adt_push_enabled` | bool | `0` | Enable/disable ADT push |
| `adt_push_provider_id` | text | `''` | Procedure provider ppid for ADT endpoint |
| `adt_push_template_id` | text | `''` | Template ID override (empty = use default) |

#### 5. `src/Services/PatientService.php` (READ ONLY - No Changes in This Phase)

Registers ADT push listeners in constructor:
```php
static $adtListenerRegistered = false;
if (!$adtListenerRegistered && !empty($GLOBALS['adt_push_enabled'])) {
    require_once($GLOBALS['fileroot'] . "/library/adt_push_listener.php");
    $this->getEventDispatcher()->addListener(
        PatientCreatedEvent::EVENT_HANDLE, 'adt_push_on_patient_created'
    );
    $this->getEventDispatcher()->addListener(
        PatientUpdatedEvent::EVENT_HANDLE, 'adt_push_on_patient_updated'
    );
    $adtListenerRegistered = true;
}
```

Events are dispatched at:
- Line 181: `PatientCreatedEvent` after `insertPatient()`
- Line 267: `PatientUpdatedEvent` after `databaseUpdate()` (flat array format)
- Line 330: `PatientUpdatedEvent` after `update()` by UUID (ProcessingResult format — wrapped array)

---

## Database Configuration

### HL7 Message Templates

Templates are stored in `hl7_message_templates` table and take priority over the hardcoded fallback.

**ADT^A04 Template (ID=2)**:
```
MSH|^~\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.4\r
EVN|{event.type}|{sys.timestamp}\r
PID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}||{patient.race}|{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_email}|{patient.phone_biz_raw}|{patient.language}|{patient.marital_status}|||{patient.ss_raw}|||{patient.ethnicity}\r
PV1|1|||||||{provider.att_full}|{provider.ref_full}|\r
```

**ADT^A08 Template (ID=6)**: Same PID line as A04 — PID-3 must be `{patient.pid}` (OpenEMR internal pid).

> **Important**: The A08 template was previously using `{patient.alt_id}` for PID-3, which resolves to `pubpid`. Since A04 stores `{patient.pid}` as the External MRN in eCW, sending `{patient.alt_id}` in A08 caused eCW's "additional check rule" to fail (PID-3 mismatch → new patient created instead of update). Fixed July 29, 2026 — see Bug #7.

**Important flags**: Both templates must have `is_default = 1` and `active = 1`.

### Procedure Provider Configuration (ppid=2)

| Field | Value |
|-------|-------|
| Name | `eCW ADT Outbound` |
| Protocol | `MLLP` |
| Remote Host | `host.docker.internal` |
| Remote Port | `10005` |
| send_app_id | `OPENEMR` |
| send_fac_id | `DE_FACILITY` |
| recv_app_id | `ECW` |
| recv_fac_id | (empty) |
| DorP | `T` (Test) |

### Global Settings

| Setting | Value |
|---------|-------|
| `adt_push_enabled` | `1` |
| `adt_push_provider_id` | `2` |
| `adt_push_template_id` | (empty — uses default template by message_type) |

---

## OIE Channel Configuration

### CH-F: ADT Patient Push

**File**: `oie/channels/CH-F_MLLP_ADT_Patient_OpenEMR_Receiver.xml`

| Property | Value |
|----------|-------|
| Channel ID | `ch-f-mllp-adt-patient-openemr` |
| Channel Name | `CH-F_MLLP_ADT_Patient_OpenEMR_Receiver` |
| Source | TCP Listener (MLLP) on port **10005** |
| Destination Host | `host.docker.internal` (test) / `10.7.106.3` (prod) |
| Destination Port | `10006` (test receiver) / `10005` (prod eCW) |
| Data Type | HL7V2 |
| Queue | Enabled (retry 3x, 5s interval) |

**Source transformer**: Logs MSH (type, control ID, sending/receiving apps), EVN (event type), PID (full demographics), PV1 (patient class, providers).

**Response transformer**: Parses ACK from eCW — logs AA (accepted), AE (error), AR (rejected).

### Docker Port Mapping

In `healthcare_setup/docker-compose.yml`:
```yaml
ports:
  - "10005:10005"   # CH-F ADT outbound
```

### Importing and Deploying the Channel

```bash
# Import channel
curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  -H "Content-Type: application/xml" \
  -X POST "https://localhost:8443/api/channels" \
  -d @oie/channels/CH-F_MLLP_ADT_Patient_OpenEMR_Receiver.xml

# Deploy channel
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

### Test Receiver Script

**File**: `docker/development-easy/test_ecw_adt_receiver.py`

A Python MLLP receiver that simulates eCW's ADT inbound interface. Parses and displays all received ADT messages, returns proper HL7 ACK responses.

```bash
# Start the test receiver on port 10006 (where OIE CH-F forwards to):
python3 -u /Users/apple/Desktop/openemr/docker/development-easy/test_ecw_adt_receiver.py --port 10006

# Options:
#   --port 10006       Port to listen on
#   --host 0.0.0.0     Bind address
#   --ack-code AE      Simulate error responses (AA/AE/AR)
```

### Testing ADT^A04 (Create Patient)

1. Start the test receiver: `python3 -u test_ecw_adt_receiver.py --port 10006`
2. Ensure OIE CH-F channel is deployed and STARTED
3. Create a new patient in OpenEMR UI (fill in all demographic fields for a complete message)
4. The receiver will display the parsed ADT^A04 message

### Testing ADT^A08 (Update Patient)

1. Same setup as above
2. Edit an existing patient's demographics in OpenEMR UI (change phone, address, etc.)
3. Save the changes
4. The receiver will display the parsed ADT^A08 message with updated data

### Testing via CLI (inside Docker container)

```bash
# Create a patient programmatically
docker exec development-easy-openemr-1 php -r "
\$_GET['site'] = 'default';
\$ignoreAuth = true;
require_once('/var/www/localhost/htdocs/openemr/interface/globals.php');
use OpenEMR\Services\PatientService;
\$result = (new PatientService())->insert([
    'fname' => 'Test', 'lname' => 'Patient', 'mname' => 'A',
    'DOB' => '1990-01-15', 'sex' => 'Male', 'ss' => '123-45-6789',
    'phone_home' => '(555) 123-4567', 'email' => 'test@example.com',
    'street' => '123 Main St', 'city' => 'Boston', 'state' => 'MA', 'postal_code' => '02101',
    'race' => 'White', 'ethnicity' => 'Not Hispanic or Latino',
    'language' => 'English', 'status' => 'single',
    'providerID' => '1',
]);
echo \$result->isValid() ? 'PID=' . \$result->getData()[0]['pid'] : 'FAILED';
"

# Update a patient (needs UUID)
docker exec development-easy-openemr-1 php -r "
\$_GET['site'] = 'default';
\$ignoreAuth = true;
require_once('/var/www/localhost/htdocs/openemr/interface/globals.php');
use OpenEMR\Services\PatientService;
use OpenEMR\Common\Uuid\UuidRegistry;
\$row = sqlQuery('SELECT uuid FROM patient_data WHERE pid = 27');
\$uuid = UuidRegistry::uuidToString(\$row['uuid']);
\$result = (new PatientService())->update(\$uuid, ['phone_home' => '(555) 999-0000']);
echo \$result->isValid() ? 'SUCCESS' : 'FAILED';
"
```

### Verification Checklist

| Test | Expected Result |
|------|----------------|
| Create patient with all fields | ADT^A04 with all PID fields populated |
| Create patient with minimal fields | ADT^A04 with empty optional fields (no `^^^`) |
| Update patient demographics | ADT^A08 with updated data |
| Patient with provider assigned | PV1-7 shows `NPI^Last^First^MI` |
| Patient without provider | PV1-7 is empty (not `^^^`) |
| Phone format | 10 digits only: `5551234567` (not `(555)123-4567`) |
| SSN format | 9 digits only: `123456789` (not `123-45-6789`) |
| Email in PID-13 | `5551234567^email@test.com` |
| No email in PID-13 | `5551234567` (no trailing `^`) |
| PV1-2 Patient Class | Empty (not `O`) |
| HL7 Version | `2.4` (not `2.3`) |
| MSH-8 Security | Empty |
| Audit log | `adt_patient_push` entries for both A04 and A08 |

---

## Bugs Found and Fixed

### 1. ADT^A08 Silently Failing (Critical)

**Problem**: `PatientUpdatedEvent::getNewPatientData()` returns different data formats depending on which update method is used:
- `PatientService::databaseUpdate()` (by pid): Returns flat array `['pid' => 25, ...]`
- `PatientService::update()` (by UUID): Returns ProcessingResult format `[0 => ['pid' => 25, ...]]`

The listener checked `$newData['pid']` which was null for the UUID path, causing it to silently return.

**Fix**: Added array unwrapping in `adt_push_listener.php`:
```php
if (isset($newData[0]) && is_array($newData[0])) {
    $newData = $newData[0];
}
```

### 2. PV1 Showing `^^^` When No Provider

**Problem**: Database template had individual provider placeholders with hardcoded `^` separators: `{provider.att_npi}^{provider.att_lname}^{provider.att_fname}^{provider.att_mname}`. When all values were empty, the result was `^^^`.

**Fix**: Added composite `{provider.att_full}` and `{provider.ref_full}` placeholders that use `hl7Provider()` which returns empty string when no provider is assigned.

### 3. Phone Number Format

**Problem**: `hl7Phone()` from `gen_hl7_order.inc.php` formats as `(555)123-4567`. eCW spec sample shows `5551234567` (10 digits only).

**Fix**: Added `hl7PhoneDigits()` function that strips to 10 digits. Template uses `{patient.phone_home_raw}` / `{patient.phone_biz_raw}` instead of `{patient.phone_home}`.

### 4. PID-13 Trailing `^` When No Email

**Problem**: Template had `{patient.phone_home_raw}^{patient.email}`. When email was empty, result was `5551234567^` with trailing caret.

**Fix**: Added composite `{patient.phone_email}` placeholder that only includes `^email` when email is non-empty.

### 5. ADT^A08 Template Not Found

**Problem**: ADT^A08 template was created with `is_default = 0`. The `load_hl7_template()` function queries `WHERE is_default = 1 AND active = 1`, so it never matched.

**Fix**: Set `is_default = 1` for the ADT^A08 template.

### 7. ADT^A08 Creates Duplicate Patient in eCW (Critical — July 29, 2026)

**Problem**: The ADT^A08 template was using `{patient.alt_id}` for PID-3. At A08 time, `{patient.alt_id}` resolves to `pubpid` (eCW account number, e.g., `56157`). However, the A04 template uses `{patient.pid}` (OpenEMR internal pid, e.g., `282`) for PID-3. This mismatch caused eCW's "additional check rule" to fail:

1. A04 sends PID-3 = `282` (OpenEMR pid) → eCW stores External MRN = `282` for account `56157`
2. A08 sends PID-3 = `56157` (pubpid) → eCW checks: does account `56157` have External MRN `56157`? No — it has `282` → **additional check fails → new patient created (duplicate)**

eCW error message: *"The matched patient was not updated due to the failure of the additional check rule. The Account No and/or Ext MRN sent in the message is not present for the matched patient, resulting in a new patient being created."*

**Root cause**: A04 and A08 templates used different values for PID-3 — A04 used `{patient.pid}`, A08 used `{patient.alt_id}`.

**Fix**: Changed A08 template PID-3 from `{patient.alt_id}` to `{patient.pid}`:

```
-- Before (wrong):
PID|1|{patient.pubpid}|{patient.alt_id}||{patient.lname}^...

-- After (correct):
PID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^...
```

Now A04 and A08 both send PID-3 = OpenEMR pid. eCW's additional check passes and demographics are updated without creating a duplicate. Confirmed working with patient IN 16 (pid=282, eCW Acc: 56160) on July 29, 2026.

### 6. Template Overriding Code Changes

**Problem**: Database templates take priority over the hardcoded fallback in `gen_hl7_adt.inc.php`. Old templates (with version 2.3, missing new fields) were still active, so code changes had no effect.

**Fix**: Updated all database templates to match the new eCW-compliant format.

---

## Troubleshooting

### No ADT message sent on patient create/update

1. Check globals: `adt_push_enabled` = 1, `adt_push_provider_id` = valid ppid
2. Check procedure provider exists: `SELECT * FROM procedure_providers WHERE ppid = 2`
3. Check template is active and default: `SELECT id, message_type, is_default, active FROM hl7_message_templates WHERE message_type LIKE 'ADT%'`
4. Check OpenEMR logs: `docker logs development-easy-openemr-1 2>&1 | tail -30`

### ADT^A04 works but ADT^A08 doesn't

- Verify the `adt_push_listener.php` has the ProcessingResult array unwrapping fix (lines 136-138)
- Verify ADT^A08 template has `is_default = 1`: `SELECT is_default FROM hl7_message_templates WHERE message_type = 'ADT^A08'`
- Check audit log: `SELECT * FROM log WHERE event = 'adt_patient_push' ORDER BY id DESC LIMIT 5`

### Connection refused / MLLP timeout

- OIE must be running with port 10005 mapped: `docker ps | grep oie`
- Verify port mapping in `docker-compose.yml`: `10005:10005`
- From OpenEMR container: `nc -z host.docker.internal 10005` should succeed
- If port was recently added, OIE container must be **recreated** (not just restarted): `docker compose up -d oie`

### Messages arrive at OIE but not at eCW/receiver

- Check CH-F channel is STARTED (not just deployed)
- Check destination host/port in channel XML
- For local testing: destination should be `host.docker.internal:10006`
- For production: destination should be `10.7.106.3:10005`

### Python receiver shows no output

- Use `python3 -u` flag (unbuffered) when redirecting to file: `python3 -u test_ecw_adt_receiver.py --port 10006 > log.txt`
- Without `-u`, Python buffers stdout and output may not appear

### Audit Log Query

```sql
-- Check ADT push events
SELECT id, date, event, CONVERT(comments USING utf8) AS comments
FROM log
WHERE event = 'adt_patient_push'
ORDER BY id DESC
LIMIT 10;
```

---

## What Was Done Manually (Database & Docker — Not in Git)

These changes were made directly on the local dev environment and are **NOT** in the git codebase. They must be replicated on any environment where this feature is deployed.

### 1. Database: HL7 Message Templates Created/Updated

The `hl7_message_templates` table needs two ADT templates. These were created/updated via PHP scripts run inside the Docker container.

**Table schema**:
```sql
CREATE TABLE hl7_message_templates (
  id int(11) NOT NULL AUTO_INCREMENT,
  template_name varchar(127) NOT NULL,
  message_type varchar(31) NOT NULL DEFAULT 'MDM^T02',
  template_body text NOT NULL,
  description varchar(255) NOT NULL DEFAULT '',
  is_default tinyint(1) NOT NULL DEFAULT 0,
  active tinyint(1) NOT NULL DEFAULT 1,
  created_by bigint(20) DEFAULT NULL,
  date_created datetime NOT NULL DEFAULT current_timestamp(),
  last_updated datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id)
);
```

**SQL to create/update the templates** (run this inside OpenEMR's database):

```sql
-- ADT^A04 template (new patient registration)
-- Check if it already exists
SELECT id FROM hl7_message_templates WHERE message_type = 'ADT^A04';

-- If it exists, update it:
UPDATE hl7_message_templates
SET template_body = 'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.4\rEVN|{event.type}|{sys.timestamp}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}||{patient.race}|{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_email}|{patient.phone_biz_raw}|{patient.language}|{patient.marital_status}|||{patient.ss_raw}|||{patient.ethnicity}\rPV1|1|||||||{provider.att_full}|{provider.ref_full}|\r',
    template_name = 'Default ADT^A04 (eCW-compatible)',
    is_default = 1,
    active = 1,
    last_updated = NOW()
WHERE message_type = 'ADT^A04';

-- If it does NOT exist, insert it:
INSERT INTO hl7_message_templates (template_name, message_type, template_body, is_default, active)
VALUES (
  'Default ADT^A04 (eCW-compatible)',
  'ADT^A04',
  'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.4\rEVN|{event.type}|{sys.timestamp}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}||{patient.race}|{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_email}|{patient.phone_biz_raw}|{patient.language}|{patient.marital_status}|||{patient.ss_raw}|||{patient.ethnicity}\rPV1|1|||||||{provider.att_full}|{provider.ref_full}|\r',
  1,
  1
);

-- ADT^A08 template (patient update) — same body, different message_type
SELECT id FROM hl7_message_templates WHERE message_type = 'ADT^A08';

-- If it exists, update it:
UPDATE hl7_message_templates
SET template_body = 'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.4\rEVN|{event.type}|{sys.timestamp}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}||{patient.race}|{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_email}|{patient.phone_biz_raw}|{patient.language}|{patient.marital_status}|||{patient.ss_raw}|||{patient.ethnicity}\rPV1|1|||||||{provider.att_full}|{provider.ref_full}|\r',
    template_name = 'eCW ADT Update',
    is_default = 1,
    active = 1,
    last_updated = NOW()
WHERE message_type = 'ADT^A08';

-- If it does NOT exist, insert it:
INSERT INTO hl7_message_templates (template_name, message_type, template_body, is_default, active)
VALUES (
  'eCW ADT Update',
  'ADT^A08',
  'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.4\rEVN|{event.type}|{sys.timestamp}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}||{patient.race}|{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_email}|{patient.phone_biz_raw}|{patient.language}|{patient.marital_status}|||{patient.ss_raw}|||{patient.ethnicity}\rPV1|1|||||||{provider.att_full}|{provider.ref_full}|\r',
  1,
  1
);

-- VERIFY both templates exist and are active+default
SELECT id, message_type, template_name, is_default, active
FROM hl7_message_templates
WHERE message_type LIKE 'ADT%'
ORDER BY id;
```

**CRITICAL**: Both templates MUST have `is_default = 1` AND `active = 1`. If `is_default = 0`, the template engine will not find them and the hardcoded fallback will be used instead (which also works, but the template path is preferred).

### 2. Database: Procedure Provider for ADT Endpoint

A procedure provider record configures where OpenEMR sends the MLLP messages. On local dev, this is ppid=2.

**SQL to check/create** (adjust values for your environment):

```sql
-- Check if ADT procedure provider exists
SELECT ppid, name, protocol, remote_host, send_app_id, send_fac_id, recv_app_id, DorP
FROM procedure_providers
WHERE name LIKE '%ADT%' OR name LIKE '%eCW%ADT%';

-- If it doesn't exist, create one (note the ppid returned):
INSERT INTO procedure_providers (name, protocol, remote_host, send_app_id, send_fac_id, recv_app_id, recv_fac_id, DorP, active)
VALUES ('eCW ADT Outbound', 'MLLP', '<OIE_HOST>:<OIE_PORT>', 'OPENEMR', '<FACILITY_ID>', 'ECW', '', 'P', 1);

-- Note the ppid from the INSERT (or SELECT after):
SELECT LAST_INSERT_ID();
```

**Local dev values** (ppid=2):
| Field | Local Dev Value | Production Value |
|-------|----------------|------------------|
| name | `eCW ADT Outbound` | `eCW ADT Outbound` |
| protocol | `MLLP` | `MLLP` |
| remote_host | `host.docker.internal:10005` | `<PROD_OIE_HOST>:<PORT>` |
| send_app_id | `OPENEMR` | `OPENEMR` (or practice code) |
| send_fac_id | `DE_FACILITY` | `<PROD_FACILITY_ID>` |
| recv_app_id | `ECW` | `ECW` |
| recv_fac_id | (empty) | (empty or eCW facility) |
| DorP | `T` (Test) | `P` (Production) |

### 3. Database: Global Settings

```sql
-- Enable ADT push and set the provider ID
-- Replace '2' with the actual ppid from your procedure_providers table

-- Check current values
SELECT gl_name, gl_value FROM globals WHERE gl_name IN ('adt_push_enabled', 'adt_push_provider_id', 'adt_push_template_id');

-- Set them (INSERT if they don't exist, UPDATE if they do)
INSERT INTO globals (gl_name, gl_value) VALUES ('adt_push_enabled', '1')
ON DUPLICATE KEY UPDATE gl_value = '1';

INSERT INTO globals (gl_name, gl_value) VALUES ('adt_push_provider_id', '2')
ON DUPLICATE KEY UPDATE gl_value = '2';

-- Template ID can be left empty (uses default template by message_type)
INSERT INTO globals (gl_name, gl_value) VALUES ('adt_push_template_id', '')
ON DUPLICATE KEY UPDATE gl_value = '';
```

Or set via the OpenEMR UI: **Administration > Globals > Connectors** tab.

### 4. Docker: OIE Port Mapping

Port `10005` must be mapped in the OIE docker-compose.yml:

```yaml
# In healthcare_setup/docker-compose.yml under the oie service:
services:
  oie:
    ports:
      - "10005:10005"   # CH-F ADT outbound from OpenEMR
      # ... other ports ...
```

**After adding the port**, the OIE container must be **recreated** (not just restarted):
```bash
cd /path/to/healthcare_setup
docker compose up -d oie
```

### 5. OIE: Channel Import and Deploy

The CH-F channel XML must be imported and deployed on OIE.

**Current channel XML**: `oie/channels/CH-F_MLLP_ADT_Patient_OpenEMR_Receiver.xml`

**Current channel config** (local dev — destination points to test receiver):
- Source port: `10005`
- Destination host: `host.docker.internal`
- Destination port: `10006` (dummy test receiver)

---

## Live Deployment Guide (Dev & Production)

### What to Tell DevOps

Here is exactly what needs to happen to deploy this on live dev and live production environments.

### Part A: Code Changes (Git — Merge the Branch)

These 4 files have been modified and need to be merged via PR:

| File | Changes | Lines Changed |
|------|---------|---------------|
| `interface/orders/gen_hl7_adt.inc.php` | Rewritten for eCW spec: expanded SQL with provider JOINs, new helper functions (`hl7PhoneDigits`, `hl7SSNRaw`, `hl7Provider`), PV1-2 empty, phone as digits, etc. | +108/-33 |
| `library/adt_push_listener.php` | Bug fix: unwrap ProcessingResult array format for ADT^A08 | +5 |
| `library/hl7_template_engine.inc.php` | New ADT placeholders: `{patient.phone_email}`, `{patient.phone_home_raw}`, `{patient.phone_biz_raw}`, `{patient.ss_raw}`, `{patient.race}`, `{patient.ethnicity}`, `{patient.language}`, `{patient.marital_status}`, `{provider.att_full}`, `{provider.ref_full}`, etc. | +54 |
| `library/globals.inc.php` | Minor (already had ADT globals from previous work) | +1 |

**Branch**: `de-theme-trial` (current working branch)

```bash
# On the live dev server, after PR is merged:
cd /path/to/openemr
git pull origin master   # or whatever branch was merged to
```

### Part B: Database Commands (Run on Live Dev OpenEMR DB)

After the code is deployed, run these SQL commands on the OpenEMR database.

**Option 1: Via MySQL CLI inside Docker**:
```bash
# Find the OpenEMR container name
docker ps | grep openemr

# Get into MySQL
docker exec -it <openemr-container> mysql -u root -p openemr
# (password depends on your setup — check sqlconf.php)
```

**Option 2: Via PHP script inside Docker**:
```bash
# Copy and run a setup script
docker cp setup_adt_live.php <openemr-container>:/tmp/
docker exec <openemr-container> php /tmp/setup_adt_live.php
```

**The SQL to run** (copy-paste into MySQL or put in a PHP script):

```sql
-- =============================================
-- STEP 1: Create/Update ADT^A04 template
-- =============================================
INSERT INTO hl7_message_templates (template_name, message_type, template_body, is_default, active)
SELECT 'Default ADT^A04 (eCW-compatible)', 'ADT^A04',
  'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.4\rEVN|{event.type}|{sys.timestamp}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}||{patient.race}|{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_email}|{patient.phone_biz_raw}|{patient.language}|{patient.marital_status}|||{patient.ss_raw}|||{patient.ethnicity}\rPV1|1|||||||{provider.att_full}|{provider.ref_full}|\r',
  1, 1
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM hl7_message_templates WHERE message_type = 'ADT^A04'
);

-- If it already exists, update it:
UPDATE hl7_message_templates
SET template_body = 'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.4\rEVN|{event.type}|{sys.timestamp}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}||{patient.race}|{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_email}|{patient.phone_biz_raw}|{patient.language}|{patient.marital_status}|||{patient.ss_raw}|||{patient.ethnicity}\rPV1|1|||||||{provider.att_full}|{provider.ref_full}|\r',
    template_name = 'Default ADT^A04 (eCW-compatible)',
    is_default = 1, active = 1, last_updated = NOW()
WHERE message_type = 'ADT^A04';

-- =============================================
-- STEP 2: Create/Update ADT^A08 template
-- =============================================
INSERT INTO hl7_message_templates (template_name, message_type, template_body, is_default, active)
SELECT 'eCW ADT Update', 'ADT^A08',
  'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.4\rEVN|{event.type}|{sys.timestamp}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}||{patient.race}|{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_email}|{patient.phone_biz_raw}|{patient.language}|{patient.marital_status}|||{patient.ss_raw}|||{patient.ethnicity}\rPV1|1|||||||{provider.att_full}|{provider.ref_full}|\r',
  1, 1
FROM DUAL WHERE NOT EXISTS (
  SELECT 1 FROM hl7_message_templates WHERE message_type = 'ADT^A08'
);

UPDATE hl7_message_templates
SET template_body = 'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.4\rEVN|{event.type}|{sys.timestamp}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}||{patient.race}|{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_email}|{patient.phone_biz_raw}|{patient.language}|{patient.marital_status}|||{patient.ss_raw}|||{patient.ethnicity}\rPV1|1|||||||{provider.att_full}|{provider.ref_full}|\r',
    template_name = 'eCW ADT Update',
    is_default = 1, active = 1, last_updated = NOW()
WHERE message_type = 'ADT^A08';

-- =============================================
-- STEP 3: Create/Update procedure provider
-- =============================================
-- CHECK if ADT provider already exists:
SELECT ppid, name, remote_host, DorP FROM procedure_providers WHERE name LIKE '%ADT%';

-- If it exists, update the remote_host for the target environment:
-- For LIVE DEV (pointing to dev OIE):
--   UPDATE procedure_providers SET remote_host = '<DEV_OIE_HOST>:10005', DorP = 'T' WHERE ppid = <ID>;
-- For LIVE PROD (pointing to prod OIE):
--   UPDATE procedure_providers SET remote_host = '<PROD_OIE_HOST>:10005', DorP = 'P' WHERE ppid = <ID>;

-- If it does NOT exist, create it:
-- For LIVE DEV:
INSERT INTO procedure_providers (name, protocol, remote_host, send_app_id, send_fac_id, recv_app_id, recv_fac_id, DorP, active)
VALUES ('eCW ADT Outbound', 'MLLP', '<DEV_OIE_HOST>:10005', 'OPENEMR', '<FACILITY_ID>', 'ECW', '', 'T', 1);
-- NOTE THE PPID: SELECT LAST_INSERT_ID();

-- =============================================
-- STEP 4: Set global settings
-- =============================================
-- Replace '2' with the actual ppid from Step 3
INSERT INTO globals (gl_name, gl_value) VALUES ('adt_push_enabled', '1')
ON DUPLICATE KEY UPDATE gl_value = '1';

INSERT INTO globals (gl_name, gl_value) VALUES ('adt_push_provider_id', '<PPID>')
ON DUPLICATE KEY UPDATE gl_value = '<PPID>';

INSERT INTO globals (gl_name, gl_value) VALUES ('adt_push_template_id', '')
ON DUPLICATE KEY UPDATE gl_value = '';

-- =============================================
-- STEP 5: Verify everything
-- =============================================
SELECT id, message_type, template_name, is_default, active FROM hl7_message_templates WHERE message_type LIKE 'ADT%';
SELECT ppid, name, protocol, remote_host, DorP FROM procedure_providers WHERE name LIKE '%ADT%';
SELECT gl_name, gl_value FROM globals WHERE gl_name LIKE 'adt_push%';
```

### Part C: OIE Setup (Run on Live OIE Server)

#### C1. Add port mapping to OIE docker-compose.yml

```yaml
# Add to the oie service ports section:
ports:
  - "10005:10005"   # CH-F ADT outbound from OpenEMR
```

Then recreate the OIE container:
```bash
cd /path/to/healthcare_setup
docker compose up -d oie
# MUST be 'up -d' (recreate), not just 'restart'
```

#### C2. Update CH-F channel XML for the target environment

Before importing, edit the channel XML to set the correct destination:

**For LIVE DEV** (forward to a test receiver or eCW test environment):
```xml
<!-- In CH-F_MLLP_ADT_Patient_OpenEMR_Receiver.xml -->
<!-- Find and update these lines in the destination connector: -->
<remoteAddress>host.docker.internal</remoteAddress>    <!-- or eCW test server IP -->
<remotePort>10006</remotePort>                         <!-- or eCW test port -->
```

**For LIVE PRODUCTION** (forward to real eCW):
```xml
<remoteAddress>10.7.106.3</remoteAddress>              <!-- real eCW server IP -->
<remotePort>10005</remotePort>                         <!-- real eCW ADT port -->
```

Also update the deploy script log messages if desired (search for `host.docker.internal:10006` in the XML and update).

#### C3. Import and deploy the channel

```bash
# Delete old channel if it exists (optional — skip if first time)
curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  -X DELETE "https://<OIE_HOST>:8443/api/channels/ch-f-mllp-adt-patient-openemr"

# Import the channel
curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  -H "Content-Type: application/xml" \
  -X POST "https://<OIE_HOST>:8443/api/channels" \
  -d @oie/channels/CH-F_MLLP_ADT_Patient_OpenEMR_Receiver.xml

# Deploy all channels
curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  -H "Content-Type: application/json" \
  -X POST "https://<OIE_HOST>:8443/api/channels/_redeployAll"

# Verify channel is STARTED
curl -sk -u admin:admin \
  -H "X-Requested-With: OpenAPI" \
  "https://<OIE_HOST>:8443/api/channels/statuses" | grep -A2 "ch-f-mllp-adt"
```

**OIE API credentials**: `admin:admin` (or whatever is configured on the live OIE)
**Required header**: `X-Requested-With: OpenAPI` (without this, OIE returns 401)

### Part D: Verification After Deployment

After all parts (A, B, C) are done:

1. **Create a test patient** in the live dev OpenEMR UI with all fields filled
2. **Check OIE logs** for the ADT^A04 message:
   ```bash
   docker logs oie 2>&1 | grep "\[CH-F\]" | tail -20
   ```
3. **Check OpenEMR audit log**:
   ```sql
   SELECT id, date, event FROM log WHERE event = 'adt_patient_push' ORDER BY id DESC LIMIT 5;
   ```
4. **Update the test patient** (change phone number or address)
5. **Verify ADT^A08** appears in OIE logs and audit log
6. If forwarding to eCW, confirm eCW received and processed the messages

### Summary Checklist for DevOps

| Step | Where | What | Command/Action |
|------|-------|------|----------------|
| 1 | Git | Merge PR with code changes (4 files) | `git pull` on live dev |
| 2 | OpenEMR DB | Run SQL: Create ADT templates (A04 + A08) | See Part B Step 1-2 |
| 3 | OpenEMR DB | Run SQL: Create/update procedure provider | See Part B Step 3 |
| 4 | OpenEMR DB | Run SQL: Set globals (enable + ppid) | See Part B Step 4 |
| 5 | OIE docker-compose | Add port `10005:10005` | Edit yaml, `docker compose up -d oie` |
| 6 | OIE channel XML | Set destination host:port for environment | Edit XML before import |
| 7 | OIE API | Import + deploy CH-F channel | See Part C Step 3 |
| 8 | Verify | Create patient, check OIE logs + audit log | See Part D |

### Environment-Specific Values to Fill In

| Placeholder | Description | Example (Local Dev) |
|-------------|-------------|---------------------|
| `<OIE_HOST>` | OIE server hostname/IP | `localhost` (local), `oie.yourdomain.com` (prod) |
| `<DEV_OIE_HOST>` | OIE host reachable from OpenEMR container | `host.docker.internal` |
| `<PROD_OIE_HOST>` | Production OIE host | `host.docker.internal` or actual IP |
| `<FACILITY_ID>` | OpenEMR facility identifier | `DE_FACILITY` |
| `<PPID>` | Procedure provider ID from Step 3 | `2` |
| `<ECW_HOST>` | eCW server IP (for OIE destination) | `10.7.106.3` |
| `<ECW_PORT>` | eCW ADT inbound port | `10005` |

---

## Test Results (Live eCW — July 29, 2026)

End-to-end testing performed with real eCW, confirming both ADT^A04 and ADT^A08 work correctly with no duplicate patient creation.

### ADT^A04 — Patient IN 16 (pid=282, eCW Acc: 56160)

| Field | Value |
|-------|-------|
| OpenEMR pid | 282 |
| eCW Account (pubpid) | 56160 |
| Message sent | `PID\|1\|282\|282\|282\|IN 16^Patient^\|\|20260710\|M\|...` |
| Result | **Pass ✅** — Patient created in eCW with account 56160 |

### ADT^A08 — Patient IN 16 (pid=282, eCW Acc: 56160)

| Field | Value |
|-------|-------|
| OpenEMR pid | 282 |
| eCW Account (pubpid) | 56160 |
| Change tested | Sex: M → F |
| Message sent | `PID\|1\|56160\|282\|\|IN 16^Patient^\|\|20260710\|F\|...` |
| Result | **Pass ✅** — Demographics updated in eCW, **no duplicate patient created** |

### Key Fix Applied

The A08 template PID-3 was changed from `{patient.alt_id}` (= pubpid) to `{patient.pid}` (= OpenEMR internal pid). This ensures the External MRN in A08 matches what eCW stored from the original A04, satisfying eCW's additional check rule. See Bug #7 for full details.

### eCW Matching Considerations

- PID-2 (pubpid) is the eCW account number. PID-3 (pid) is the External MRN eCW stores for cross-reference.
- Initially pubpid = pid (same number), but once eCW assigns its own account number via the reflex A04, pubpid becomes the eCW-assigned value.
- The inbound ADT channel (CH-H) is now operational and handles receiving eCW's MRN and updating pubpid — see [ECW_ADT_Outbound.md](./ECW_ADT_Outbound.md)

**eCW matching levels for A08** (from eCW ADT Inbound spec):

| Level | Matching Fields | Notes |
|-------|----------------|-------|
| 1a | PID-3 (Ext MRN) + PID-7 (DOB) | Primary — uses our OpenEMR pid |
| 1b | PID-2 (eCW Account) + PID-7 (DOB) | Secondary |
| 2 | PID-5 (Name) + PID-7 (DOB) | Fallback |

After matching, eCW applies an **additional check rule**: the PID-3 value in the A08 must match the External MRN stored from the original A04. If PID-3 differs, eCW creates a new patient instead of updating.

**Fields that must NOT change in A08** (used for matching):
- PID-7 (DOB) — present in all match levels; changing DOB always creates a duplicate
- PID-2 (eCW Account / pubpid) — used in Level 1b
- PID-5 (Patient Name) — used in Level 2

**Safely updatable fields**: address, phone, SSN, race, ethnicity, language, marital status, providers.

### Re-push Prevention

The listener has a guard: `if (!empty($GLOBALS['_adt_receiving_in_progress']))` — this prevents infinite loops when an inbound ADT creates/updates a patient. The inbound handler sets this flag before modifying patient data.
