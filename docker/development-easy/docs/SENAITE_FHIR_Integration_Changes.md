# SENAITE FHIR Integration — Outbound & Inbound Changes

**Date:** 3 July 2026
**Channels:**
- CH-OpenEMR_to_SENAITE_ORM_to_FHIR (OIE port 6006) — outbound orders
- CH-SENAITE_DiagnosticReport_Poller (ch-senaite-dr-poller-v3) — inbound results

**Scope:** Outbound order channel FHIR compliance, inbound poller structured results, and OpenEMR-side processing

---

## Background

Kurt Johnson (Interoperability Architect, NARALabs SL) shared the updated SENAITE FHIR Implementation Guide at **https://fhir.senaite.org**. A gap analysis comparing the spec against our implementation identified issues in both the outbound ORM-to-FHIR channel and the inbound DiagnosticReport poller.

### Outbound Gaps (Order Channel)

| Priority | Gap | Spec Reference | Status |
|----------|-----|----------------|--------|
| HIGH | `orderDetail[]` entries missing required `code` property | [Lab Request & Results](https://fhir.senaite.org/lab-request-and-results.html) | **FIXED** |
| LOW | No support for sentinel code `30954-2` | [Lab Request & Results](https://fhir.senaite.org/lab-request-and-results.html) | **FIXED** |
| MEDIUM | No order cancellation/revocation capability | [Lab Request & Results](https://fhir.senaite.org/lab-request-and-results.html) — `$revoke` operation | **FIXED** |
| LOW | Status mapping not logged | [Concept Map](https://fhir.senaite.org/concept-map.html) | **FIXED** |

### Inbound Gaps (Poller / OpenEMR Processing)

| Priority | Gap | Status |
|----------|-----|--------|
| HIGH | No Observation processing (discrete results) — clinicians only see PDFs, not structured lab values | **FIXED** |
| HIGH | Multi-test orders route all results to first test (seq=1) | **FIXED** |
| MEDIUM | No `procedure_order` status update when results arrive | **FIXED** |
| MEDIUM | Lab ID mismatch — MLLP listener uses `lab_id=0`, orders created with specific lab_id | **FIXED** |
| MEDIUM | Unit truncation — `^` in units (e.g., `x10^3/uL`) treated as HL7 component separator | **FIXED** |
| MEDIUM | Reported date shows `0000-00-00` — OBR-22 empty | **FIXED** |

---

## SENAITE FHIR Spec Context (from NARALabs)

### Spec Pages Used

| Page | URL | Relevance |
|------|-----|-----------|
| Lab Request & Results | https://fhir.senaite.org/lab-request-and-results.html | orderDetail structure, $revoke, ordering scenarios |
| Concept Map | https://fhir.senaite.org/concept-map.html | SENAITE object to FHIR resource mappings |
| Artefacts | https://fhir.senaite.org/artifacts.html | All FHIR profiles and examples |
| Encodings | https://fhir.senaite.org/encodings.html | LOINC/SNOMED code systems |
| Identifiers | https://fhir.senaite.org/identifiers.html | Patient/org/practitioner identifier patterns |

### SENAITE Ordering Scenarios (per spec)

The spec defines four ways to order tests via `ServiceRequest.code` + `ServiceRequest.orderDetail[]`:

| Scenario | code | orderDetail | Behavior |
|----------|------|-------------|----------|
| Defer to panel | Panel LOINC (e.g. `58410-2`) | Empty/omitted | SENAITE creates all tests in that panel |
| Full elaboration | Panel LOINC | All panel tests listed | Exactly those tests created |
| Panel + extras | Panel LOINC | Panel tests + extra codes | Panel plus additional tests |
| Arbitrary tests | `30954-2` (sentinel) | Individual test codes | Only listed tests, no panel validation |

**Validation rule:** You cannot send a partial subset of a panel's tests. If the CBC panel has 9 tests and you list only 5, SENAITE returns `400 Bad Request` with an OperationOutcome listing the missing codes.

### ServiceRequest.orderDetail[] Structure (per spec)

Each individual test gets one entry in `orderDetail[]`. The `parameter` backbone must include both a `code` (always `"test-code"` from SENAITE's CodeSystem) and a `valueCodeableConcept` (the LOINC code of the test):

```json
"orderDetail": [{
    "parameter": [{
        "code": {
            "coding": [{
                "system": "http://fhir.senaite.org/CodeSystem/senaite-order-detail-parameter-cs",
                "code": "test-code"
            }]
        },
        "valueCodeableConcept": {
            "coding": [{
                "system": "http://loinc.org",
                "code": "718-7",
                "display": "Hemoglobin"
            }]
        }
    }]
}]
```

### $revoke Operation (per spec)

Cancel or reject a sample after submission:

```
POST {fhir_base}/ServiceRequest/{senaite-service-request-id}/$revoke
Content-Type: application/fhir+json

{
    "resourceType": "Parameters",
    "parameter": [
        {"name": "reason", "valueString": "Sample lost in transit"}
    ]
}
```

- Without reason body -> sample state becomes `cancelled`
- With reason -> sample state becomes `rejected`
- Response: `200 OK` with updated ServiceRequest (`status: revoked`, incremented `versionId`)

### SENAITE Status Mappings (per spec)

| SENAITE Sample State | FHIR Status | Notes |
|---------------------|-------------|-------|
| `sample_received` | `preliminary` | Sample arrived at lab |
| `to_be_verified` | `preliminary` | Results entered, pending QC |
| `verified` | `preliminary` | QC passed, awaiting publish |
| `published` | `final` | Report finalized, ready for clinician |
| `invalid` | `entered-in-error` | Sample declared invalid |
| `rejected` | `cancelled` | Sample rejected (with reason) |
| `cancelled` | `cancelled` | Sample cancelled (no reason) |
| `retracted` | `entered-in-error` | Results retracted |

### SENAITE to FHIR Concept Map

| SENAITE Object | FHIR Resource | Direction |
|----------------|---------------|-----------|
| AnalysisRequest | DiagnosticReport | Outbound (results) |
| AnalysisRequest | Specimen | Bidirectional |
| Patient | Patient | Bidirectional |
| Client Contact | Practitioner | Bidirectional |
| Client | Organization | Bidirectional |
| Analysis | Observation | Outbound (results) |
| Instrument | Device | Outbound |

---

## Files Modified

### Outbound (Order Channel)

| File | Location | Purpose |
|------|----------|---------|
| `CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml` | `/Archive 4/healthcare_setup/oie/channels/` | OIE channel (source transformer, destination filter, response transformer, deploy script) |
| `gen_hl7_order.inc.php` | `/interface/orders/` | Added `gen_hl7_cancel_order()` function |
| `common.php` | `/interface/forms/procedure_order/` | Added Cancel Lab Order button and POST handler |

### Inbound (Poller + OpenEMR Processing)

| File | Location | Purpose |
|------|----------|---------|
| `CH-SENAITE_DiagnosticReport_Poller.xml` | `/Archive 4/healthcare_setup/oie/channels/` | OIE channel — added `fetchObservations()`, `buildORU()`, `escapeHL7()`, `extractPlacerOrder()`, `mapFhirStatusToHL7()` |
| `mllp_listener.php` | `/library/` | Added `mllp_resolve_lab_id()`, `mllp_has_placer_order()`, updated `mllp_dispatch()` for bidirectional mode |
| `receive_hl7_results.inc.php` | `/interface/orders/` | Added `rhl7BuildBidiSeqMap()` for per-OBX routing, order status update in `rhl7FlushMain()` |

---

## Outbound Change 1: Fix orderDetail[] Structure

### Problem

The `parameter` entries in `orderDetail[]` were missing the required `code` property. SENAITE could reject or misinterpret the order because it couldn't identify the parameter type.

**Before (non-compliant):**
```json
"parameter": [{
    "valueCodeableConcept": {
        "coding": [{ "system": "http://loinc.org", "code": "6690-2", "display": "White Blood Cells" }]
    }
}]
```

**After (compliant with SENAITE spec):**
```json
"parameter": [{
    "code": {
        "coding": [{
            "system": "http://fhir.senaite.org/CodeSystem/senaite-order-detail-parameter-cs",
            "code": "test-code"
        }]
    },
    "valueCodeableConcept": {
        "coding": [{ "system": "http://loinc.org", "code": "6690-2", "display": "White Blood Cells" }]
    }
}]
```

### What Changed

1. **Extracted `makeOrderDetailEntry(loincCode, loincDisplay)` helper function** at the top of the source transformer script. This builds a single compliant orderDetail entry and is reused everywhere.

2. **Replaced all 3 push locations** to use the helper:

| Location | Code Path | Description |
|----------|-----------|-------------|
| OBX loop | Dynamic from OpenEMR | Reads `PANEL_COMPONENT` OBX segments sent by OpenEMR when child tests have LOINC standard codes |
| Panel map loop | Hardcoded fallback | Expands 4 known panels (CBC, Electrolyte, CMP, Lipid) when no OBX segments present |
| Single test | Passthrough | Sends individual test codes as-is from OBR-4 |

### How the 3 Code Paths Work

```
Incoming HL7 ORM^O01
    |
    v
Step 1: Scan for OBX segments with OBX-3 = "PANEL_COMPONENT"
    |-- Found? --> Use them (dynamic, preferred path)
    |-- Empty?
    v
Step 2: Look up test code in hardcoded panelComponents map
    |-- Found? --> Expand panel (CBC -> 9 tests, CMP -> 13 tests, etc.)
    |-- Not found?
    v
Step 3: Is it 30954-2? --> Scan OBR segments (Change 2)
    |-- No?
    v
Step 4: Send as single test (passthrough)
```

### Hardcoded Panel Map

The channel includes a fallback map for 4 panels. This exists because OpenEMR does not send panel component OBX segments by default -- the child procedure types in OpenEMR don't have LOINC standard codes set.

| Panel Code | Panel Name | Expands To |
|------------|-----------|------------|
| `58410-2` | CBC | 9 tests: WBC (6690-2), RBC (789-8), Hemoglobin (718-7), Hematocrit (4544-3), MCV (787-2), MCH (785-6), MCHC (786-4), Platelets (777-3), RDW (788-0) |
| `55231-5` | Electrolyte | 3 tests: Chloride (2075-0), Potassium (2823-3), Sodium (2951-2) |
| `24323-8` | Comprehensive Metabolic | 13 tests: Glucose (2345-7), BUN (3094-0), Creatinine (2160-0), Na, K, Cl, Ca, Albumin, Bilirubin, ALT, AST, ALP, Total Protein |
| `57698-3` | Lipid | 4 tests: Cholesterol (2093-3), Triglycerides (2571-8), HDL (2085-9), LDL (13457-7) |

All other tests (Glucose, D-Dimer, Ferritin, HBA1c, Troponin, etc.) pass through as single tests -- they are **not hardcoded**.

---

## Outbound Change 2: Sentinel Code 30954-2 Support

### Problem

LOINC code `30954-2` ("Relevant diagnostic tests and/or laboratory data") is a sentinel -- it means "run whatever tests are listed on this order." It's not an actual analyte. Previously, the channel would push `30954-2` itself into SENAITE's orderDetail, which SENAITE can't map to a real test.

### What Changed

Added an `else if (testCode === '30954-2')` branch in the source transformer. When the channel encounters this sentinel:

1. It does NOT push `30954-2` into orderDetail
2. Instead, it scans all OBR segments in the HL7 message for individual test codes
3. Each non-sentinel OBR test code gets added to orderDetail via `makeOrderDetailEntry()`
4. If no individual test codes are found in OBR segments, it logs a warning

### When This Fires

This fires when all three conditions are met:
- No `PANEL_COMPONENT` OBX segments in the HL7 (Step 1 empty)
- `testCode` is not in the hardcoded panel map (Step 2 miss)
- `testCode === '30954-2'` (Step 3 match)

---

## Outbound Change 3: Order Cancellation / Revocation

This is the largest outbound change, spanning all 3 files.

### Architecture

```
OpenEMR UI                   OIE Channel (port 6006)              SENAITE LIMS
----------                   ----------------------               -----------
Click "Cancel Lab Order"
  |
  v
gen_hl7_cancel_order()
  Generates ORM^O01
  with ORC-1 = "CA"
  |
  v
send_hl7_order() via MLLP ----> Source Transformer
                                   Detects ORC-1 = "CA"
                                   |
                                   v
                                 httpsGet()
                                   GET /ServiceRequest?identifier={placer#}
                                                                      ----> Finds ServiceRequest
                                                                      <---- Returns SR ID
                                   |
                                   v
                                 httpsPost()
                                   POST /ServiceRequest/{id}/$revoke
                                                                      ----> Cancels sample
                                                                      <---- 200 OK
                                   |
                                   v
                                 destinationSet.removeAll()
                                   (no FHIR Bundle sent)
                                   |
  <---- ACK ----------------------+
  |
  v
UPDATE order_status = 'canceled'
Append to order log file
Reload page (button disappears)
```

### 3A: OIE Channel Changes

**HTTPS Helper Functions** (`httpsGet()` and `httpsPost()`):
- Added before the main `try` block in the source transformer
- Use Apache HttpClient (`Packages.org.apache.http.impl.client.HttpClients`)
- SSL trust-all via `new SSLContextBuilder()` (not `.create()` -- OIE/Rhino requirement)
- Basic Auth using the same credentials as the FHIR Sender destination
- Base URL: `https://lab.doctorsexpress.ky/@@FHIR/r5`

**Cancel Detection** (inside the `try` block, before UUID generation):
1. Reads ORC-1 from the first ORC segment
2. If ORC-1 = `"CA"`:
   - Extracts placer order number from ORC-2
   - `GET {SENAITE_BASE}/ServiceRequest?identifier={placerOrderNum}` to find the SENAITE ServiceRequest
   - `POST {SENAITE_BASE}/ServiceRequest/{id}/$revoke` to cancel/reject the sample
   - Stores results in `channelMap` (`isCancel`, `cancelSuccess`, `cancelMsg`, `placerOrderNum`)
   - Calls `destinationSet.removeAll()` to skip the FHIR Sender destination (no empty Bundle sent)
   - Returns early -- the entire new-order Bundle building is skipped
3. If ORC-1 is not `"CA"`: falls through to existing new-order logic

**Response Transformer Update:**
- Added early return check: if `channelMap.get('isCancel')` is `'true'`, logs the cancel result and returns without processing any SENAITE response
- Uses `'' + channelMap.get(...)` for Java String to JS string coercion before comparison

### 3B: gen_hl7_cancel_order() PHP Function

**File:** `interface/orders/gen_hl7_order.inc.php`

Generates a minimal ORM^O01 with 3 segments:

| Segment | Key Fields |
|---------|------------|
| MSH | Same encoding/apps as normal orders, message type ORM^O01 |
| PID | Minimal: PID, patient name, DOB, sex |
| ORC | **ORC-1 = "CA"** (Cancel), ORC-2 = zero-padded order ID, ORC-9 = timestamp, ORC-12 = ordering provider |

**Validations (returns error string if any fail):**
- Order must exist in the database with valid related data
- `date_transmitted` must be set (can't cancel what was never sent)
- `order_status` must not already be `'canceled'`

### 3C: Cancel Lab Order Button and Handler

**File:** `interface/forms/procedure_order/common.php`

**Button** (in the form button bar, between "Transmit Order" and "Cancel/Exit"):
- Red `btn-danger` with `fa-ban` icon: "Cancel Lab Order"
- JavaScript `confirm()` dialog: "Are you sure you want to cancel this lab order? This will revoke the order in SENAITE LIMS."
- Only visible when ALL conditions are met:
  - `date_transmitted` is set (order was transmitted)
  - `order_status` is not `'canceled'` (not already canceled)
  - `lab_id` matches the `lims_push_provider_id` global setting (order is for SENAITE, not another lab)

**Handler** (triggered by `$_POST['bn_cancel_lab_order']`):
1. CSRF token verification
2. Queries order details from database
3. Calls `gen_hl7_cancel_order()` to generate the cancel HL7
4. Calls `send_hl7_order()` to send via MLLP to OIE port 6006
5. On success:
   - Updates `procedure_order.order_status` to `'canceled'`
   - Appends cancel log entry to the order log file
   - Redirects (page reload -- button disappears since order is now canceled)
6. On failure: displays error message on the form

---

## Outbound Change 4: Status Mapping Logging

### Problem

There was no visibility into what SENAITE state a sample transitions to when an order is created or canceled.

### What Changed

**New order (response transformer):**
After a successful FHIR Bundle POST, the channel now logs:
```
[CH-SENAITE-ORM] Order 0025 -> ServiceRequest created | SENAITE sample state: sample_received
```

**Canceled order (source transformer + response transformer):**
After a successful `$revoke`, the channel logs:
```
[CH-SENAITE-ORM] Order 0025 -> revoked | SENAITE sample state: cancelled
```

---

## Inbound Change 5: ORU^R01 Structured Results (Poller)

### Problem

The DiagnosticReport poller only sent MDM^T02 messages (PDF documents). Clinicians had to open the PDF to see lab values -- there were no discrete/structured results in OpenEMR's procedure results screen.

### What Changed

The poller now fetches individual Observation resources from SENAITE and builds an ORU^R01 message with OBX segments for each observation, sent via MLLP before the MDM^T02 PDF message.

**New functions added to the channel:**

| Function | Purpose |
|----------|---------|
| `fetchObservations(resultRefs)` | Fetches each Observation resource from SENAITE FHIR R5 and extracts code, value, unit, range, flag |
| `extractPlacerOrder(fullDr)` | Extracts the OpenEMR `procedure_order_id` from the DiagnosticReport's `identifier[]` (use=secondary) |
| `mapFhirStatusToHL7(fhirStatus)` | Converts FHIR status (`final`/`preliminary`) to HL7 OBR-25 code (`F`/`P`/`C`) |
| `escapeHL7(s)` | Escapes HL7 special characters: `^` -> `\S\`, `\|` -> `\F\`, `\` -> `\E\` |
| `buildORU(...)` | Builds the ORU^R01 HL7 message with MSH, PID, OBR, and OBX segments |

**ORU^R01 message structure:**

```
MSH|^~\&|OIE_SENAITE|SENAITE LIMS (NARALabs)|OPENEMR|FAC|{ts}||ORU^R01|{ctrl}|P|2.3
PID|1|{pid}|{pid}||{lastName}^{firstName}||||||||||||
OBR|1|{placerOrder}||{code}^{display}^LN|||{ts}|||||||||||||||{ts}|||{status}
OBX|1|NM|6690-2^Leukocytes^LN||7.5|x10\S\3/uL||N|||F
OBX|2|NM|789-8^Erythrocytes^LN||4.8|x10\S\6/uL||N|||F
...
```

Key OBR fields:
- **OBR-2**: Placer order number (OpenEMR `procedure_order_id`, zero-padded)
- **OBR-7**: Observation date/time (populates "Collected" column)
- **OBR-22**: Results report date/time (populates "Reported" column)
- **OBR-25**: Result status (`F`=final, `P`=preliminary)

### HL7 Escaping

Units like `x10^3/uL` contain `^` which is the HL7 component separator. Without escaping, the unit would be truncated to `x10`. The `escapeHL7()` function converts `^` to `\S\` before embedding in OBX fields. On the OpenEMR side, `rhl7Text()` reverses the escape (`\S\` -> `^`) when storing.

---

## Inbound Change 6: MLLP Listener Lab ID Resolution

### Problem

The MLLP listener called `receive_hl7_results()` with `lab_id=0` and `direction='R'` (results-only mode). Since SENAITE orders were created with a specific `lab_id` (e.g., 3), the order matching query `WHERE lab_id = 0 AND control_id = ?` never found the existing order, creating duplicate orders instead of linking results.

### What Changed

**File:** `library/mllp_listener.php`

Added two helper functions:

```php
function mllp_resolve_lab_id($hl7)
// Extracts MSH-4 (Sending Facility) from the HL7 message
// Looks up procedure_providers WHERE name = MSH-4
// Returns ppid if found, or 0 if not

function mllp_has_placer_order($hl7)
// Checks if OBR-2 contains a non-zero integer
// Returns true if a valid placer order number is present
```

Updated `mllp_dispatch()`:

```php
$lab_id = mllp_resolve_lab_id($hl7);
$direction = ($lab_id > 0 && mllp_has_placer_order($hl7)) ? 'B' : 'R';
$result = receive_hl7_results($hl7, $matchreq, $lab_id, $direction, false);
```

- **Direction `B` (Bidirectional):** Uses `intval(OBR-2)` directly as `procedure_order_id` for exact order matching
- **Direction `R` (Results-only):** Legacy mode for unknown senders (backward-compatible)

**Requirement:** MSH-4 in the ORU message must match `procedure_providers.name` in OpenEMR. For SENAITE, this is `SENAITE LIMS (NARALabs)`.

---

## Inbound Change 7: Per-OBX Routing for Multi-Test Orders

### Problem

SENAITE sends **one OBR** with a generic code (`30954-2`) containing **all** observations regardless of which ordered test they belong to. For a multi-test order (e.g., CBC + CRP + SPEP), all OBX results were routed to the first ordered test (seq=1). The other tests showed empty results.

### What Changed

**File:** `interface/orders/receive_hl7_results.inc.php`

Added `rhl7BuildBidiSeqMap()` function that builds a LOINC-code-to-seq map using the `procedure_type` parent-child hierarchy:

```php
function rhl7BuildBidiSeqMap($order_id, $lab_id) {
    $map = array();
    // For each ordered test (procedure_order_code):
    //   1. Map the test's own code to its seq
    //   2. Look up the test in procedure_type (type='ord', lab_id matches)
    //   3. Find all child result types (type='res' with parent=ord)
    //   4. Map each child result code to the parent test's seq
    return $map;
}
```

Example for an order with CRP (seq=1), SPEP (seq=2), CBC (seq=3):

| Result Code | Maps To Seq | Parent Test |
|-------------|-------------|-------------|
| `1988-5` (CRP) | 1 | CRP |
| `13978-2` (SPEP) | 2 | SPEP |
| `6690-2` (WBC) | 3 | CBC |
| `789-8` (RBC) | 3 | CBC |
| `718-7` (Hemoglobin) | 3 | CBC |
| `4544-3` (Hematocrit) | 3 | CBC |
| `777-3` (Platelets) | 3 | CBC |
| `785-6` (MCH) | 3 | CBC |
| `786-4` (MCHC) | 3 | CBC |
| `787-2` (MCV) | 3 | CBC |
| `788-0` (RDW) | 3 | CBC |

During OBX processing, each result is routed to the correct report entry. Separate `procedure_report` rows are created per seq dynamically during processing.

**Requirement:** The `procedure_type` table must have the correct parent-child hierarchy -- each orderable test (`type='ord'`) needs child result types (`type='res'`) with LOINC `procedure_code` matching the OBX-3 codes from SENAITE.

---

## Inbound Change 8: Order Status Update on Results

### Problem

When lab results arrived, the `procedure_order.order_status` was not updated. Orders stayed in their transmitted state even after results were received.

### What Changed

**File:** `interface/orders/receive_hl7_results.inc.php`

Added status update logic in `rhl7FlushMain()` after inserting the procedure_report row:

| Report Status | Order Status Set To |
|---------------|---------------------|
| `final` | `complete` |
| `prelim`, `correct`, `review` | `reported` |

A guard prevents a preliminary result from downgrading a previously completed order:

```sql
UPDATE procedure_order SET order_status = ?
WHERE procedure_order_id = ? AND order_status NOT IN ('complete')
```

---

## Compliance Summary

### Outbound (Order Channel)

| Feature | Spec | Status |
|---------|------|--------|
| `orderDetail[].parameter[].code` property | Required | **COMPLIANT** |
| Sentinel code `30954-2` handling | Supported | **COMPLIANT** |
| Order revocation (`$revoke`) | Available | **COMPLIANT** |
| Status mapping logging | Implied | **COMPLIANT** |
| `ServiceRequest.code` (panel ordering) | Required | COMPLIANT (unchanged) |
| Bundle structure (5 resources) | Required | COMPLIANT (unchanged) |
| SENAITE profile URLs | Required | COMPLIANT (unchanged) |
| `SenaiteClient` extension | Required | COMPLIANT (unchanged) |

### Inbound (Poller + OpenEMR)

| Feature | Status |
|---------|--------|
| Structured results (ORU^R01 with OBX per observation) | **COMPLIANT** |
| Per-OBX routing for multi-test orders | **COMPLIANT** |
| Lab ID resolution from MSH-4 | **COMPLIANT** |
| Bidirectional order matching (OBR-2 placer order number) | **COMPLIANT** |
| HL7 escaping for units with `^` character | **COMPLIANT** |
| OBR-22 reported date populated | **COMPLIANT** |
| Order status update on result arrival | **COMPLIANT** |
| PDF document delivery (MDM^T02) | COMPLIANT (unchanged) |

### Remaining Gaps

| Gap | Impact | Priority |
|-----|--------|----------|
| Reference ranges empty | SENAITE does not provide `referenceRange` in Observation resources; the Range column in OpenEMR is blank | LOW (SENAITE-side limitation) |
| No status-based filtering on poll | May deliver preliminary PDFs alongside final results | LOW |

---

## Deployment

### Deploy OIE Channels

```bash
# Outbound order channel
docker cp "CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml" oie:/tmp/channel.xml
docker exec oie curl -sk -u admin:admin \
    -H "X-Requested-With: XMLHttpRequest" \
    -H "Content-Type: application/xml" \
    -X PUT \
    --data-binary @"/tmp/channel.xml" \
    "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1"

# Inbound poller channel (CRITICAL: use --data-binary, not -d)
docker cp "CH-SENAITE_DiagnosticReport_Poller.xml" oie:/tmp/ch_dr_v3.xml
docker exec oie curl -sk -u admin:admin \
    -H "X-Requested-With: OpenEMR" \
    -H "Content-Type: application/xml" \
    -X POST \
    --data-binary @"/tmp/ch_dr_v3.xml" \
    "https://localhost:8443/api/channels"

# Restart OIE to redeploy
docker restart oie
```

### PHP Files

The PHP files (`gen_hl7_order.inc.php`, `common.php`, `mllp_listener.php`, `receive_hl7_results.inc.php`) are mounted into the OpenEMR container via Docker volume. Changes are live immediately -- no restart needed. However, the MLLP listener process must be restarted to pick up changes to `mllp_listener.php`:

```bash
docker exec development-easy-openemr-1 pkill -f mllp_listener.php
docker exec -d development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
```

### Verify Deployment

```bash
# Check outbound channel deploy logs
docker logs oie 2>&1 | grep "deploy:" | grep "SENAITE" | tail -15

# Check inbound poller is polling
docker logs oie --tail 30 2>&1 | grep "SENAITE-DR"

# Test outbound: create and transmit an order
docker logs oie 2>&1 | grep "SENAITE-ORM" | tail -10

# Test inbound: wait for poll after SENAITE finalization
docker logs oie 2>&1 | grep "SENAITE-DR.*OBR\|SENAITE-DR.*OBX\|SENAITE-DR.*ACK" | tail -20
```

---

## Port Reference

| Port | Service | Direction | Purpose |
|------|---------|-----------|---------|
| 6006 | OIE MLLP Listener | OpenEMR -> OIE | Receives ORM^O01 orders (new + cancel) |
| 443 | SENAITE FHIR API | OIE -> SENAITE | Sends FHIR Bundles and $revoke calls |
| 6661 | OpenEMR MLLP Listener | OIE -> OpenEMR | Receives ORU^R01 (structured results) and MDM^T02 (PDF documents) |
| 4080 | OIE HTTP Listener | Control -> OIE | Stop/resume poller via SENAITE_DR_Control channel |

---

## References

- SENAITE FHIR Implementation Guide: https://fhir.senaite.org
- Lab Request & Results workflow: https://fhir.senaite.org/lab-request-and-results.html
- Concept Map: https://fhir.senaite.org/concept-map.html
- SENAITE Artefacts (profiles & examples): https://fhir.senaite.org/artifacts.html
- DiagnosticReport Poller detailed guide: `SENAITE_DiagnosticReport_Poller_Guide.md`
- Outbound order channel guide: `OpenEMR_to_SENAITE_ORM_to_FHIR.md`
