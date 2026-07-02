# SENAITE Outbound Order Channel — FHIR Spec Compliance Changes

**Date:** 2 July 2026
**Channel:** CH-OpenEMR_to_SENAITE_ORM_to_FHIR (OIE port 6006)
**Scope:** Outbound order channel and OpenEMR UI only — DiagnosticReport poller not modified

---

## Background

Kurt Johnson (Interoperability Architect, NARALabs SL) shared the updated SENAITE FHIR Implementation Guide at **https://fhir.senaite.org**. A gap analysis comparing the spec against our implementation identified four issues in the outbound ORM-to-FHIR channel:

| Priority | Gap | Spec Reference |
|----------|-----|----------------|
| HIGH | `orderDetail[]` entries missing required `code` property | [Lab Request & Results](https://fhir.senaite.org/lab-request-and-results.html) |
| LOW | No support for sentinel code `30954-2` | [Lab Request & Results](https://fhir.senaite.org/lab-request-and-results.html) |
| MEDIUM | No order cancellation/revocation capability | [Lab Request & Results](https://fhir.senaite.org/lab-request-and-results.html) — `$revoke` operation |
| LOW | Status mapping not logged | [Concept Map](https://fhir.senaite.org/concept-map.html) |

All four gaps have now been addressed. This document details each change.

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

| File | Location | Purpose |
|------|----------|---------|
| `CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml` | `/Archive 4/healthcare_setup/oie/channels/` | OIE channel (source transformer, destination filter, response transformer, deploy script) |
| `gen_hl7_order.inc.php` | `/interface/orders/` | Added `gen_hl7_cancel_order()` function |
| `common.php` | `/interface/forms/procedure_order/` | Added Cancel Lab Order button and POST handler |

---

## Change 1: Fix orderDetail[] Structure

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

The channel includes a fallback map for 4 panels. This exists because OpenEMR does not send panel component OBX segments by default — the child procedure types in OpenEMR don't have LOINC standard codes set.

| Panel Code | Panel Name | Expands To |
|------------|-----------|------------|
| `58410-2` | CBC | 9 tests: WBC (6690-2), RBC (789-8), Hemoglobin (718-7), Hematocrit (4544-3), MCV (787-2), MCH (785-6), MCHC (786-4), Platelets (777-3), RDW (788-0) |
| `55231-5` | Electrolyte | 3 tests: Chloride (2075-0), Potassium (2823-3), Sodium (2951-2) |
| `24323-8` | Comprehensive Metabolic | 13 tests: Glucose (2345-7), BUN (3094-0), Creatinine (2160-0), Na, K, Cl, Ca, Albumin, Bilirubin, ALT, AST, ALP, Total Protein |
| `57698-3` | Lipid | 4 tests: Cholesterol (2093-3), Triglycerides (2571-8), HDL (2085-9), LDL (13457-7) |

All other tests (Glucose, D-Dimer, Ferritin, HBA1c, Troponin, etc.) pass through as single tests — they are **not hardcoded**.

### How to Test

1. Open a patient in OpenEMR
2. Create a Procedure Order with Lab set to **SENAITE LIMS (NARALabs)**
3. Select a panel test (e.g., CBC panel `58410-2`) or a single test (e.g., Glucose `2345-7`)
4. Click **Transmit Order**
5. Check OIE logs:
   ```bash
   docker logs oie 2>&1 | grep "SENAITE-ORM" | tail -15
   ```
6. Verify SENAITE received the order at `https://lab.doctorsexpress.ky`

**Expected log output (panel):**
```
Panel 58410-2 expanded via hardcoded map (9 analyses)
Order 0025 -> SENAITE OK (5/5 resources created)
```

**Expected log output (single test):**
```
Single test 2345-7 (no panel expansion)
Order 0025 -> SENAITE OK (5/5 resources created)
```

---

## Change 2: Sentinel Code 30954-2 Support

### Problem

LOINC code `30954-2` ("Relevant diagnostic tests and/or laboratory data") is a sentinel — it means "run whatever tests are listed on this order." It's not an actual analyte. Previously, the channel would push `30954-2` itself into SENAITE's orderDetail, which SENAITE can't map to a real test.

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

### Current Impact

None of the current SENAITE LIMS procedure types in OpenEMR use code `30954-2`. This change is defensive — it handles a case that could arise from:
- External systems (eCW) sending orders with this code
- Future procedure type configuration using it as a catch-all
- Custom test combinations that don't belong to a named panel

### How to Test

1. In OpenEMR, go to **Admin -> Procedures -> Configuration**
2. Under SENAITE LIMS, create a new procedure type with Standard Code = `30954-2`
3. Add child test entries with individual LOINC codes
4. Create and transmit an order using this procedure type
5. Check OIE logs:
   ```bash
   docker logs oie 2>&1 | grep "30954-2\|Sentinel" | tail -5
   ```

**Expected log output:**
```
Sentinel 30954-2: built orderDetail from 3 OBR segments
```

---

## Change 3: Order Cancellation / Revocation

This is the largest change, spanning all 3 files.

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
- SSL trust-all via `new SSLContextBuilder()` (not `.create()` — OIE/Rhino requirement)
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
   - Returns early — the entire new-order Bundle building is skipped
3. If ORC-1 is not `"CA"`: falls through to existing new-order logic

**Response Transformer Update:**
- Added early return check: if `channelMap.get('isCancel')` is `'true'`, logs the cancel result and returns without processing any SENAITE response
- Uses `'' + channelMap.get(...)` for Java String to JS string coercion before comparison

**Deploy Script Update:**
- Added `CANCEL  : ORC-1=CA -> $revoke SENAITE ServiceRequest` line
- Added `STATUS  : new order -> sample_received | cancel -> cancelled` line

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
   - Redirects (page reload — button disappears since order is now canceled)
6. On failure: displays error message on the form

### How to Test

1. Create a new Procedure Order for **SENAITE LIMS (NARALabs)**
2. **Transmit** it — verify SENAITE receives it
3. Go back to the order form — the red **Cancel Lab Order** button appears
4. Click it, confirm the dialog
5. Verify results:

**OIE logs:**
```bash
docker logs oie 2>&1 | grep "CANCEL\|revoke" | tail -10
```

Expected output:
```
CANCEL ORDER DETECTED (ORC-1=CA)
Cancel target placer#: 0025
[CANCEL] GET https://lab.doctorsexpress.ky/@@FHIR/r5/ServiceRequest?identifier=0025
[CANCEL] Found ServiceRequest ID: abc123
[CANCEL] POST https://lab.doctorsexpress.ky/@@FHIR/r5/ServiceRequest/abc123/$revoke
[CANCEL] Revoke response: HTTP 200
Order 0025 -> revoked | SENAITE sample state: cancelled
Cancel complete: SUCCESS - ServiceRequest abc123 revoked successfully
```

**OpenEMR database:**
```bash
docker exec development-easy-openemr-1 php -r '
$_GET["site"]="default"; $ignoreAuth=true;
$_SESSION["site_id"]="default"; $_SESSION["authUser"]="admin";
$_SESSION["authProvider"]="Default"; $_SESSION["authUserID"]=1;
require_once("/var/www/localhost/htdocs/openemr/interface/globals.php");
$r = sqlQuery("SELECT order_status FROM procedure_order WHERE procedure_order_id = 25");
echo "Order status: " . $r["order_status"] . "\n";
' 2>&1 | grep "Order"
```

Expected: `Order status: canceled`

**OpenEMR UI:** Reload the procedure order — the Cancel Lab Order button should be gone.

---

## Change 4: Status Mapping Logging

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

**Deploy script:**
Displays status mapping reference on channel deploy:
```
STATUS  : new order -> sample_received | cancel -> cancelled
```

### How to Verify

```bash
# Check for status mapping entries
docker logs oie 2>&1 | grep "SENAITE sample state" | tail -5

# Check deploy script output
docker logs oie 2>&1 | grep "STATUS" | tail -3
```

---

## Compliance Summary (After Changes)

| Feature | Spec | Before | After |
|---------|------|--------|-------|
| `orderDetail[].parameter[].code` property | Required | Missing | **COMPLIANT** |
| Sentinel code `30954-2` handling | Supported | Not implemented | **COMPLIANT** |
| Order revocation (`$revoke`) | Available | Not implemented | **COMPLIANT** |
| Status mapping logging | Implied | Not logged | **COMPLIANT** |
| `ServiceRequest.code` (panel ordering) | Required | Implemented | COMPLIANT (unchanged) |
| Bundle structure (5 resources) | Required | Implemented | COMPLIANT (unchanged) |
| SENAITE profile URLs | Required | Implemented | COMPLIANT (unchanged) |
| `SenaiteClient` extension | Required | Implemented | COMPLIANT (unchanged) |

### Remaining Gaps (not addressed in this change set)

These are inbound/poller-side gaps — outside the scope of this outbound-only change:

| Gap | Impact | Where |
|-----|--------|-------|
| No Observation processing (discrete results) | Clinicians only see PDFs, not structured lab values | DiagnosticReport poller |
| No `_include=Observation:result` on poll | Missing structured results | DiagnosticReport poller |
| No status-based filtering on poll | May deliver preliminary PDFs | DiagnosticReport poller |
| No `procedure_order` status update from poll | Order status not updated when results arrive | DiagnosticReport poller |

---

## Deployment

### Deploy OIE Channel

```bash
# Copy channel XML to OIE container and update
docker cp "/path/to/CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml" oie:/tmp/channel.xml

docker exec oie curl -sk -u admin:admin \
    -H "X-Requested-With: XMLHttpRequest" \
    -H "Content-Type: application/xml" \
    -X PUT \
    --data-binary @"/tmp/channel.xml" \
    "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1"

# Restart OIE to redeploy
docker restart oie
```

### Verify Deployment

```bash
# Check deploy logs
docker logs oie 2>&1 | grep "deploy:" | grep "SENAITE" | tail -15

# Expected lines include:
# CANCEL  : ORC-1=CA -> $revoke SENAITE ServiceRequest
# STATUS  : new order -> sample_received | cancel -> cancelled
```

### PHP Files

The PHP files (`gen_hl7_order.inc.php` and `common.php`) are mounted into the OpenEMR container via Docker volume. Changes are live immediately — no restart needed.

---

## Port Reference

| Port | Service | Direction | Purpose |
|------|---------|-----------|---------|
| 6006 | OIE MLLP Listener | OpenEMR -> OIE | Receives ORM^O01 orders (new + cancel) |
| 443 | SENAITE FHIR API | OIE -> SENAITE | Sends FHIR Bundles and $revoke calls |
| 6661 | OpenEMR MLLP Listener | OIE -> OpenEMR | Receives MDM^T02 results (inbound, not modified) |

---

## References

- SENAITE FHIR Implementation Guide: https://fhir.senaite.org
- Lab Request & Results workflow: https://fhir.senaite.org/lab-request-and-results.html
- Concept Map: https://fhir.senaite.org/concept-map.html
- SENAITE Artefacts (profiles & examples): https://fhir.senaite.org/artifacts.html
- Gap Analysis: `/Users/apple/Desktop/SENAITE_FHIR_Spec_Gap_Analysis.md`
- NARALabs Integration Context: `/Archive 4/healthcare_setup/docs/SENAITE_NARALabs_Integration_Context.md`
