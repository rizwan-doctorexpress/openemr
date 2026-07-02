# Jira Ticket Content

---

## Title

SENAITE Outbound Order Channel — FHIR Spec Compliance (orderDetail fix, 30954-2 support, order cancellation, status logging)

---

## Type

Story

---

## Priority

High

---

## Labels

`senaite`, `fhir`, `oie`, `lab-orders`, `integration`

---

## Components

- OIE Channel (CH-OpenEMR_to_SENAITE_ORM_to_FHIR)
- OpenEMR Procedure Orders

---

## Epic Link

SENAITE LIMS Integration

---

## Summary

Implement FHIR spec compliance changes to the SENAITE outbound order channel based on the updated SENAITE FHIR Implementation Guide (https://fhir.senaite.org) shared by Kurt Johnson (NARALabs). Four gaps were identified and resolved: missing `orderDetail[].parameter[].code` property, no sentinel code 30954-2 support, no order cancellation/revocation, and no status mapping visibility.

---

## Description

### Background

Kurt Johnson (Interoperability Architect, NARALabs SL — kurt@naralabs.com) shared the updated SENAITE FHIR IG. A gap analysis comparing the spec ([Lab Request & Results](https://fhir.senaite.org/lab-request-and-results.html), [Concept Map](https://fhir.senaite.org/concept-map.html)) against our outbound ORM→FHIR channel identified four compliance gaps.

**Scope:** Outbound order channel and OpenEMR UI only. The DiagnosticReport poller (inbound results) was NOT modified.

### Gap Analysis Results

| Priority | Gap | Impact |
|----------|-----|--------|
| HIGH | `orderDetail[]` parameter entries missing required `code` property | SENAITE could reject or misinterpret which tests to run |
| MEDIUM | No order cancellation capability | Orders cannot be canceled after transmission — lab must cancel manually |
| LOW | No sentinel code `30954-2` support | Cannot order arbitrary individual tests without a named panel |
| LOW | Status mapping not logged | No visibility into SENAITE sample state transitions in OIE logs |

### Changes Implemented

#### Change 1: Fix orderDetail[] Structure

**Problem:** The `parameter` entries in `orderDetail[]` were missing the required `code` property per the SENAITE FHIR spec. Each parameter must include `code.coding[].system = "http://fhir.senaite.org/CodeSystem/senaite-order-detail-parameter-cs"` and `code.coding[].code = "test-code"`.

**Fix:**
- Extracted a `makeOrderDetailEntry(loincCode, loincDisplay)` helper function that builds a spec-compliant entry with both `code` and `valueCodeableConcept`
- Replaced all 3 `orderDetailArr.push()` locations to use the helper:
  1. Dynamic path — OBX `PANEL_COMPONENT` segments from OpenEMR
  2. Fallback path — hardcoded panel expansion map (CBC, Electrolyte, CMP, Lipid)
  3. Single test path — individual test code passthrough

**File:** `CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml` (source transformer)

#### Change 2: Sentinel Code 30954-2 Support

**Problem:** LOINC `30954-2` ("Relevant diagnostic tests and/or laboratory data") is a sentinel code meaning "run all tests listed on this order." The channel was pushing `30954-2` itself as a test code to SENAITE, which is not a real analyte.

**Fix:**
- Added `else if (testCode === '30954-2')` branch in the panel expansion logic
- When encountered, scans all OBR segments for individual test codes and builds orderDetail from them
- Never pushes `30954-2` itself into orderDetail
- Logs warning if no individual test codes found in OBR segments

**File:** `CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml` (source transformer)

#### Change 3: Order Cancellation / Revocation ($revoke)

**Problem:** Once an order was transmitted to SENAITE, there was no way to cancel it from OpenEMR. The lab had to manually cancel it in the SENAITE portal.

**Fix — 3 parts across 3 files:**

**3A — OIE Channel** (`CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml`):
- Added `httpsGet()` and `httpsPost()` helper functions using Apache HttpClient with SSL trust-all and Basic Auth
- Added cancel detection: reads ORC-1 from first ORC segment; if `"CA"`:
  - Extracts placer order number from ORC-2
  - `GET /ServiceRequest?identifier={placerOrderNum}` to find the SENAITE ServiceRequest ID
  - `POST /ServiceRequest/{id}/$revoke` to cancel the sample
  - Calls `destinationSet.removeAll()` to skip the FHIR Sender (no empty Bundle sent)
  - Returns early — skips entire new-order Bundle building
- Updated response transformer with early return for cancel messages
- Updated deploy script with cancel capability and status mapping documentation

**3B — PHP Cancel Function** (`interface/orders/gen_hl7_order.inc.php`):
- Added `gen_hl7_cancel_order($orderid, &$out)` function
- Generates minimal ORM^O01 with MSH, PID (minimal), and ORC with `ORC-1 = "CA"`
- Validates: order must have `date_transmitted` set, `order_status` must not be `'canceled'`
- ORC-2 = zero-padded order ID, ORC-9 = timestamp, ORC-12 = ordering provider

**3C — Cancel Button + Handler** (`interface/forms/procedure_order/common.php`):
- Added red `btn-danger` "Cancel Lab Order" button with `fa-ban` icon
- Button only visible when: order is transmitted, not already canceled, and lab_id matches `lims_push_provider_id` (SENAITE)
- JavaScript `confirm()` dialog before submission
- POST handler: CSRF verification → `gen_hl7_cancel_order()` → `send_hl7_order()` via MLLP → on success: `UPDATE order_status = 'canceled'`, append to order log, redirect

#### Change 4: Status Mapping Logging

**Problem:** No visibility into what SENAITE sample state a sample transitions to after order creation or cancellation.

**Fix:**
- After successful order: logs `Order {num} -> ServiceRequest created | SENAITE sample state: sample_received`
- After cancel/revoke: logs `Order {num} -> revoked | SENAITE sample state: cancelled`
- Deploy script logs: `STATUS : new order -> sample_received | cancel -> cancelled`

**File:** `CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml` (response transformer, deploy script)

### Files Modified

| File | Changes |
|------|---------|
| `oie/channels/CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml` | `makeOrderDetailEntry()` helper, HTTPS helpers, cancel detection (ORC-1=CA), `$revoke` call, `destinationSet.removeAll()`, response transformer cancel handling, status logging, deploy script updates |
| `interface/orders/gen_hl7_order.inc.php` | Added `gen_hl7_cancel_order()` function |
| `interface/forms/procedure_order/common.php` | Added Cancel Lab Order button (conditional visibility) + POST handler |

### Architecture — Cancel Flow

```
OpenEMR                        OIE (port 6006)                     SENAITE
-------                        ---------------                     -------
Click "Cancel Lab Order"
  |
  v
gen_hl7_cancel_order()
  ORM^O01 with ORC-1=CA
  |
  v
send_hl7_order() ----MLLP----> Detects ORC-1=CA
                                  |
                                  v
                                GET /ServiceRequest
                                ?identifier=0025 -----------------> Finds SR
                                  |                            <--- Returns ID
                                  v
                                POST /ServiceRequest
                                /{id}/$revoke ------------------>  Sample cancelled
                                  |                            <--- 200 OK
                                  v
                                destinationSet.removeAll()
                                (no FHIR Bundle sent)
  |
  v
UPDATE order_status = 'canceled'
Log to order log file
Page reload (button disappears)
```

### SENAITE FHIR Spec References

**orderDetail structure (per spec):**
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
            "coding": [{ "system": "http://loinc.org", "code": "718-7", "display": "Hemoglobin" }]
        }
    }]
}]
```

**$revoke operation (per spec):**
```
POST {fhir_base}/ServiceRequest/{id}/$revoke

Without reason body -> sample state: cancelled
With reason body    -> sample state: rejected
Response: 200 OK with updated ServiceRequest (status: revoked)
```

**Ordering scenarios (per spec):**

| Scenario | ServiceRequest.code | orderDetail | Behavior |
|----------|-------------------|-------------|----------|
| Defer to panel | Panel LOINC | Empty | All panel tests created |
| Full elaboration | Panel LOINC | All panel tests | Exactly those tests |
| Panel + extras | Panel LOINC | Panel + extra codes | Panel plus additional |
| Arbitrary tests | `30954-2` | Individual codes | Only listed tests |

**Status mappings (per spec):**

| SENAITE State | FHIR Status | Notes |
|--------------|-------------|-------|
| `sample_received` | `preliminary` | Sample arrived |
| `to_be_verified` | `preliminary` | Results pending QC |
| `verified` | `preliminary` | QC passed |
| `published` | `final` | Report finalized |
| `cancelled` | `cancelled` | Sample cancelled |
| `rejected` | `cancelled` | Sample rejected |
| `invalid` | `entered-in-error` | Sample invalid |
| `retracted` | `entered-in-error` | Results retracted |

---

## Acceptance Criteria

- [ ] **orderDetail fix:** Transmit a CBC panel order → SENAITE accepts the Bundle with `orderDetail[].parameter[].code` present → correct analyses created
- [ ] **orderDetail fix:** Transmit a single test (e.g., Glucose 2345-7) → SENAITE accepts → single analysis created
- [ ] **30954-2:** If an order with code 30954-2 and individual test OBR segments is sent → channel builds orderDetail from OBR segments, does NOT push 30954-2 itself
- [ ] **Cancel flow:** Transmit an order → click "Cancel Lab Order" → OIE receives ORC-1=CA → queries SENAITE for ServiceRequest → posts $revoke → OpenEMR updates status to 'canceled' → button disappears on reload
- [ ] **Cancel validation:** Cannot cancel un-transmitted order (error returned)
- [ ] **Cancel validation:** Cannot cancel already-canceled order (error returned)
- [ ] **Cancel button visibility:** Button only appears when order is transmitted, not canceled, and lab_id matches SENAITE provider
- [ ] **Status logging:** OIE logs show `SENAITE sample state: sample_received` after new order and `SENAITE sample state: cancelled` after revoke
- [ ] **Deploy script:** `docker logs oie | grep deploy:` shows CANCEL and STATUS lines
- [ ] **No regression:** Existing panel and single test orders still transmit successfully to SENAITE

---

## Test Plan

### Test 1: orderDetail Structure Fix (Panel)
1. Open patient in OpenEMR
2. Create Procedure Order → Lab: SENAITE LIMS (NARALabs)
3. Select CBC panel (58410-2)
4. Click Transmit Order
5. Check OIE logs: `docker logs oie 2>&1 | grep "SENAITE-ORM" | tail -15`
6. Verify: `Panel 58410-2 expanded via hardcoded map (9 analyses)`
7. Check SENAITE portal: sample created with 9 analyses

### Test 2: orderDetail Structure Fix (Single Test)
1. Create Procedure Order → select Glucose (2345-7)
2. Transmit
3. Verify log: `Single test 2345-7 (no panel expansion)`
4. Check SENAITE: single analysis created

### Test 3: Sentinel 30954-2 (optional — requires procedure type setup)
1. Create procedure type with Standard Code = 30954-2 and child tests
2. Create and transmit order
3. Verify log: `Sentinel 30954-2: built orderDetail from N OBR segments`

### Test 4: Cancel Lab Order — Full Round Trip
1. Transmit a new order to SENAITE (any test)
2. Return to the order form
3. Verify red "Cancel Lab Order" button is visible
4. Click button → confirm dialog
5. Check OIE logs for cancel detection and $revoke
6. Check OpenEMR: order_status = 'canceled'
7. Reload form: Cancel button should be gone

### Test 5: Cancel Validations
1. Open an un-transmitted order → Cancel button should NOT be visible
2. Open an already-canceled order → Cancel button should NOT be visible
3. Open an order from a non-SENAITE lab → Cancel button should NOT be visible

### Test 6: Status Logging
1. After transmitting a new order: `docker logs oie 2>&1 | grep "SENAITE sample state"`
2. Verify: `ServiceRequest created | SENAITE sample state: sample_received`
3. After canceling: verify: `revoked | SENAITE sample state: cancelled`
4. `docker logs oie 2>&1 | grep "STATUS"` → shows `new order -> sample_received | cancel -> cancelled`

---

## Deployment Steps

```bash
# 1. Deploy OIE channel
docker cp "oie/channels/CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml" oie:/tmp/channel.xml

docker exec oie curl -sk -u admin:admin \
    -H "X-Requested-With: XMLHttpRequest" \
    -H "Content-Type: application/xml" -X PUT \
    --data-binary @"/tmp/channel.xml" \
    "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1"

docker restart oie

# 2. Verify deployment
docker logs oie 2>&1 | grep "deploy:" | grep -E "CANCEL|STATUS"

# 3. PHP files are mounted via Docker volume — changes are live immediately
```

---

## Related Links

- SENAITE FHIR IG: https://fhir.senaite.org
- Lab Request & Results: https://fhir.senaite.org/lab-request-and-results.html
- Concept Map: https://fhir.senaite.org/concept-map.html
- SENAITE Portal: https://lab.doctorsexpress.ky
- Gap Analysis: `SENAITE_FHIR_Spec_Gap_Analysis.md`
- Change Documentation: `docs/SENAITE_Outbound_Order_Channel_FHIR_Compliance_Changes.md`

---

## Remaining Gaps (Future Tickets)

These are outside the scope of this ticket (inbound/poller-side):

| Gap | Impact | Component |
|-----|--------|-----------|
| No Observation processing (discrete lab values) | Clinicians only see PDFs, not structured results in OpenEMR | DiagnosticReport poller |
| No `_include=Observation:result` on poll | Missing structured results from SENAITE | DiagnosticReport poller |
| No status-based filtering on poll | May deliver preliminary PDFs before lab finalizes | DiagnosticReport poller |
| No `procedure_order` status update from poll results | Order status not updated when results arrive | DiagnosticReport poller |
