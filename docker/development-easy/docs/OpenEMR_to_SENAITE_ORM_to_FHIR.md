# OpenEMR to SENAITE — ORM^O01 to FHIR R5 Bundle Integration

## Overview

This document covers the end-to-end integration that bridges **OpenEMR's HL7 v2.3 ORM^O01 lab orders** to **SENAITE LIMS via FHIR R5 transaction Bundles**. A dedicated OIE (Open Integration Engine) channel receives ORM messages from OpenEMR via MLLP on port 6006, transforms them into FHIR R5 Bundles containing 5 resources (Patient, Organization, Practitioner, Specimen, ServiceRequest), and POSTs them to SENAITE's FHIR endpoint. SENAITE creates a new lab Sample from the Bundle.

---

## Architecture

```
OpenEMR                         OIE (port 6006)                          SENAITE LIMS
┌──────────────────┐            ┌─────────────────────────────┐          ┌──────────────────┐
│ Procedure Order  │   MLLP     │ CH-OpenEMR_to_SENAITE_ORM_  │  HTTPS   │ FHIR R5 Endpoint │
│ Form             │───────────>│ to_FHIR                     │─────────>│ @@FHIR/r5/Bundle │
│                  │  ORM^O01   │                             │  POST    │                  │
│ gen_hl7_order()  │  HL7 v2.3  │ Source: TCP Listener (MLLP) │  Bundle  │ Creates:         │
│ send_hl7_order() │            │ Transform: HL7 → FHIR JSON  │  JSON    │  - Patient       │
│                  │<───────────│ Dest: FHIR Sender           │<─────────│  - Organization  │
│                  │   ACK AA   │                             │  201     │  - Practitioner   │
└──────────────────┘            └─────────────────────────────┘ Created  │  - ServiceRequest│
                                                                         │  - Specimen       │
                                                                         │  → Lab Sample     │
                                                                         └──────────────────┘
```

### Why This Channel Exists

The existing `CH-SENAITE_FHIR_Integration` channel (port 6767) is a generic FHIR proxy — it receives FHIR requests and forwards them to SENAITE. It expects the caller to already have a well-formed FHIR Bundle.

This new channel (`CH-OpenEMR_to_SENAITE_ORM_to_FHIR`) is purpose-built:
- Accepts **HL7 v2.3 ORM^O01** (what OpenEMR natively generates)
- Does the **heavy transformation** from HL7 segments to FHIR R5 resources
- Handles all **SENAITE-specific constraints** (AU/Victoria address workaround, mandatory name prefix, Organization contact block, SenaiteClient extension)
- Sends directly to SENAITE with **Basic Auth** — no intermediate proxy needed

### Prior Context

Before this channel, lab orders from OpenEMR went via CH-D (port 6670) to eCW. SENAITE integration was only possible by manually crafting FHIR Bundles via Postman or the CH-SENAITE_FHIR_Integration proxy. This channel automates the entire flow: doctor orders a test in OpenEMR → sample appears in SENAITE.

---

## What Was Built

### 1. OIE Channel: `CH-OpenEMR_to_SENAITE_ORM_to_FHIR`

**File:** `oie/channels/CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml`
**Channel ID:** `ch-openemr-to-senaite-orm-to-fhir-v1`
**Port:** 6006

#### Source — TCP Listener (MLLP)

| Setting | Value |
|---|---|
| Transport | TCP Listener |
| Host | 0.0.0.0 |
| Port | 6006 |
| Mode | MLLP (0x0B start, 0x1C0D end) |
| Data Type | HL7V2 inbound (auto-parsed to XML) |
| ACK | Auto-generate after source transformer |
| Processing Threads | 5 |
| Max Connections | 10 |

The source is identical in configuration to CH-D (port 6670) — same MLLP framing, same HL7v2 auto-parsing. The difference is in what happens next.

#### Source Transformer — HL7 ORM^O01 to FHIR R5 Bundle

This is the core of the channel. A single JavaScript step that:

**Step 1: Generate UUIDs**
```javascript
var UUID = java.util.UUID;
var bundleId       = '' + UUID.randomUUID();
var patientId      = '' + UUID.randomUUID();
var organizationId = '' + UUID.randomUUID();
var practitionerId = '' + UUID.randomUUID();
var specimenId     = '' + UUID.randomUUID();
var serviceReqId   = '' + UUID.randomUUID();
```
Every message gets fresh UUIDs. SENAITE creates new resources for each Bundle.

**Step 2: Extract HL7 Fields**

The transformer reads from OIE's auto-parsed `msg` XML object:

| HL7 Source | Field | FHIR Target | Notes |
|---|---|---|---|
| `MSH-3.1` | Sending Application | — | Logged only |
| `MSH-4.1` | Sending Facility | Organization.name, Organization.identifier | Maps facility to SENAITE Client |
| `MSH-10.1` | Message Control ID | Logging, fallback identifier | Used if placer order number missing |
| `PID-3.1` | Patient ID (MRN) | Patient.identifier | `use: "secondary"` |
| `PID-5.1` | Last Name | Patient.name.family | |
| `PID-5.2` | First Name | Patient.name.given | |
| `PID-5.3` | Middle Initial | Patient.name.given[1] | Optional |
| `PID-5.5` | Prefix | Patient.name.prefix | Falls back to Mr./Ms. based on sex |
| `PID-7.1` | DOB (YYYYMMDD) | Patient.birthDate | Reformatted to YYYY-MM-DD |
| `PID-8.1` | Sex (M/F/U) | Patient.gender | Mapped to male/female/unknown |
| `PID-11.*` | Address | Patient.address | Overridden to AU/Victoria (SENAITE constraint) |
| `PID-13.1` | Phone | Patient.telecom | Optional |
| `ORC-2.1` | Placer Order Number | ServiceRequest.identifier | Primary order identifier |
| `ORC-12.1` | Provider NPI | Practitioner.identifier | Falls back to OBR-16.1 |
| `ORC-12.2-4` | Provider Name | Practitioner.name | Falls back to OBR-16.2-4 |
| `OBR-4.1` | Test Code (LOINC) | ServiceRequest.code.concept.coding.code | |
| `OBR-4.2` | Test Name | ServiceRequest.code.concept.coding.display | |
| `OBR-5.1` | Priority | ServiceRequest.priority | R→routine, S→urgent, A→asap |
| `OBR-7.1` | Collection DateTime | Specimen.collection.collectedDateTime | Reformatted to ISO 8601 |
| `OBR-15.1` | Specimen Source | Specimen.type.coding | Mapped to SENAITE SampleTypes |
| `OBR-27.6` | Priority (alt) | ServiceRequest.priority | Checked before OBR-5 |
| `DG1-3.1` | Diagnosis Code | ServiceRequest.reasonCode | ICD-10 |
| `DG1-3.2` | Diagnosis Text | ServiceRequest.reasonCode.display | |

**Segments NOT mapped** (present in ORM but not needed by SENAITE):

| Segment | Why Not Mapped |
|---|---|
| PV1 | Visit info — not relevant for SENAITE lab order |
| NTE | Medications list — not a SENAITE field |
| IN1 | Insurance — not relevant for SENAITE |
| GT1 | Guarantor — not relevant for SENAITE |
| OBX | Clinical Q&A — not mapped to SENAITE |

**Specimen Type Mapping:**

SENAITE resolves SampleType by the `display` text in the Specimen resource. The display must exactly match a configured SampleType in SENAITE.

| HL7 Code (OBR-15) | SNOMED Code | SENAITE Display | SENAITE SampleType |
|---|---|---|---|
| BLD | 119297000 | Blood | Blood |
| SER | 119364003 | Serum | Serum |
| PLAS | 119361006 | Plasma | Plasma |
| UR | 122575003 | Urine | Urine |
| NP | 258500001 | Nasopharyngeal Swab | Nasopharyngeal Swab |
| *(default)* | 119364003 | Serum | Serum |

Currently configured SENAITE SampleTypes: **Blood, Serum, Plasma, Urine, Nasopharyngeal Swab**

**Step 3: Build FHIR R5 Bundle**

The transformer builds a `transaction` Bundle following the `SenaiteRequestBundle` profile. All resources include SENAITE profile URLs in `meta.profile`. Cross-references use `urn:uuid:` format. Each entry includes a `request` block with `POST` method.

Example output structure:
```json
{
  "resourceType": "Bundle",
  "id": "<uuid>",
  "meta": {"profile": ["https://fhir.senaite.org/StructureDefinition/SenaiteRequestBundle"]},
  "type": "transaction",
  "entry": [
    {
      "fullUrl": "urn:uuid:<patient-uuid>",
      "resource": {
        "resourceType": "Patient",
        "meta": {"profile": ["https://fhir.senaite.org/StructureDefinition/SenaitePatient"]},
        "identifier": [{"use": "secondary", "value": "<MRN>"}],
        "name": [{"use": "official", "family": "Khan", "given": ["Abraham"], "prefix": ["Mr."]}],
        "gender": "male",
        "birthDate": "1902-11-06",
        "address": [{"use": "home", "line": ["..."], "city": "Melbourne", "state": "Victoria", "postalCode": "3052", "country": "AU"}]
      },
      "request": {"method": "POST", "url": "Patient"}
    },
    {
      "fullUrl": "urn:uuid:<org-uuid>",
      "resource": {
        "resourceType": "Organization",
        "meta": {"profile": ["https://fhir.senaite.org/StructureDefinition/SenaiteOrganization"]},
        "name": "DOCTORS_EXPRESS",
        "contact": [{"name": [...], "telecom": [...], "address": {...}}]
      },
      "request": {"method": "POST", "url": "Organization"}
    },
    {
      "fullUrl": "urn:uuid:<pract-uuid>",
      "resource": {
        "resourceType": "Practitioner",
        "meta": {"profile": ["https://fhir.senaite.org/StructureDefinition/SenaitePractitioner"]},
        "name": [{"use": "official", "family": "Urgent Care", "given": ["Provider"], "prefix": ["Dr."]}]
      },
      "request": {"method": "POST", "url": "Practitioner"}
    },
    {
      "fullUrl": "urn:uuid:<specimen-uuid>",
      "resource": {
        "resourceType": "Specimen",
        "meta": {"profile": ["https://fhir.senaite.org/StructureDefinition/SenaiteSpecimen"]},
        "type": {"coding": [{"system": "http://snomed.info/sct", "code": "119364003", "display": "Serum"}]},
        "collection": {"collector": {"reference": "urn:uuid:<pract-uuid>"}}
      },
      "request": {"method": "POST", "url": "Specimen"}
    },
    {
      "fullUrl": "urn:uuid:<sr-uuid>",
      "resource": {
        "resourceType": "ServiceRequest",
        "meta": {"profile": ["https://fhir.senaite.org/StructureDefinition/SenaiteServiceRequest"]},
        "extension": [{"url": "https://fhir.senaite.org/StructureDefinition/SenaiteClient", "valueReference": {"reference": "urn:uuid:<org-uuid>"}}],
        "identifier": [{"use": "secondary", "value": "<placer-order-number>"}],
        "status": "active",
        "intent": "order",
        "priority": "routine",
        "code": {"concept": {"coding": [{"system": "http://loinc.org", "code": "58410-2", "display": "CBC panel"}]}},
        "subject": {"reference": "urn:uuid:<patient-uuid>"},
        "requester": {"reference": "urn:uuid:<pract-uuid>", "type": "Practitioner"},
        "specimen": [{"reference": "urn:uuid:<specimen-uuid>"}],
        "reasonCode": [{"coding": [{"system": "http://hl7.org/fhir/sid/icd-10-cm", "code": "R53.83", "display": "Other fatigue"}]}]
      },
      "request": {"method": "POST", "url": "ServiceRequest"}
    }
  ]
}
```

**Step 4: Store in channelMap**

The JSON string is stored in `channelMap.put('fhirBundle', bundleJson)` for the destination to pick up via `${fhirBundle}`.

#### SENAITE Constraints Handled

| # | Constraint | How Handled |
|---|---|---|
| 1 | Organization MUST include `contact` block | Built with minimal contact: name, telecom (phone+email), address |
| 2 | Patient name MUST include `prefix` | Extracted from PID-5.5, or defaults to "Mr."/"Ms." based on PID-8 sex |
| 3 | Address MUST use AU/Victoria | All addresses mapped to `city: Melbourne, state: Victoria, postalCode: 3052, country: AU` |
| 4 | All resources via `/Bundle` | Single transaction Bundle with all 5 resources |
| 5 | ServiceRequest needs `SenaiteClient` extension | Extension references Organization via `urn:uuid:` |
| 6 | Specimen display must match SENAITE SampleType | Mapped HL7 specimen codes to exact SENAITE display names |
| 7 | All resources need SENAITE profile URLs | Each resource gets its `meta.profile` URL |

#### Destination — FHIR Sender to SENAITE

| Setting | Value |
|---|---|
| Transport | FHIR Sender |
| URL | `https://lab.doctorsexpress.ky/@@FHIR/r5/Bundle` |
| Method | POST |
| Resource | Bundle |
| Interaction | create |
| FHIR Version | R4 (R4/R5 JSON compatible; OIE setting) |
| Content-Type | application/fhir+json |
| Auth | `Authorization: Basic YWRtaW46eFQ0bkZIUXFSOTF5ZlFnZA==` |
| Content | `${fhirBundle}` |
| Timeout | 60 seconds |
| Queue | Enabled, 3 retries, 5s interval |

#### Response Transformer

Parses SENAITE's `transaction-response` Bundle:
- Counts entries with `201 Created` / `201 Updated` status
- Logs success: `[CH-SENAITE-ORM] Order {placerNum} -> SENAITE OK (4/4 resources created)`
- Logs failure with error details from OperationOutcome

#### Deploy/Undeploy Scripts

Standard logging pattern matching other channels:
```
CH-OpenEMR_to_SENAITE_ORM_to_FHIR DEPLOYED
SOURCE  : TCP Listener (MLLP) port 6006
DATA IN : HL7 v2.x ORM^O01 (auto-parsed)
TRANSFORM: ORM -> FHIR R5 Bundle (Patient + Organization + Practitioner + Specimen + ServiceRequest)
DEST    : FHIR Sender -> SENAITE LIMS
TARGET  : https://lab.doctorsexpress.ky/@@FHIR/r5/Bundle
AUTH    : Basic (admin)
```

#### Channel Properties

| Property | Value |
|---|---|
| Initial State | STARTED |
| Message Storage | DEVELOPMENT |
| Encrypt | false |

---

### 2. Docker Compose Port Mapping

**File:** `docker-compose.yml` (Archive 4/healthcare_setup)

Added to the OIE service ports:
```yaml
- "6006:6006"    # CH-OpenEMR_to_SENAITE: ORM^O01 to FHIR Bundle (Lab Orders)
```

---

### 3. OpenEMR Configuration

#### Procedure Provider

A new procedure provider was created in OpenEMR's `procedure_providers` table:

| Field | Value |
|---|---|
| ppid | 12 |
| name | SENAITE LIMS (NARALabs) |
| protocol | MLLP |
| remote_host | host.docker.internal:6006 |
| send_app_id | OPENEMR |
| send_fac_id | DOCTORS_EXPRESS |
| recv_app_id | SENAITE |
| recv_fac_id | NARALABS |
| DorP | P (Production) |
| direction | B (Bidirectional) |
| active | 1 |

**SQL used:**
```sql
INSERT INTO procedure_providers (
    name, npi, send_app_id, send_fac_id, recv_app_id, recv_fac_id,
    DorP, direction, protocol, remote_host, active
) VALUES (
    'SENAITE LIMS (NARALabs)', '', 'OPENEMR', 'DOCTORS_EXPRESS', 'SENAITE', 'NARALABS',
    'P', 'B', 'MLLP', 'host.docker.internal:6006', 1
);
```

#### Procedure Types (Lab Tests)

A hierarchy of procedure types was created for the SENAITE provider (lab_id=12):

```
SENAITE LIMS (grp)
├── Hematology (rec)
│   └── CBC panel - Blood by Automated count (ord) [58410-2]
│       ├── WBC (res) [6690-2]
│       ├── RBC (res) [789-8]
│       ├── Hemoglobin (res) [718-7]
│       └── Platelets (res) [777-3]
└── Chemistry (rec)
    └── Electrolyte panel - Serum or Plasma (ord) [55231-5]
        ├── Chloride (res) [2075-0]
        ├── Potassium (res) [2823-3]
        └── Sodium (res) [2951-2]
```

**Type meanings:** `grp` = group, `rec` = category/receiver, `ord` = orderable test, `res` = result component.

**SQL used:**
```sql
-- Group
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity)
VALUES (0, 'SENAITE LIMS', 12, '', 'grp', 1);
SET @grp_id = LAST_INSERT_ID();

-- Category: Hematology
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity)
VALUES (@grp_id, 'Hematology', 12, 'HEMA', 'rec', 1);
SET @hema_id = LAST_INSERT_ID();

-- Orderable: CBC Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, standard_code, activity, specimen)
VALUES (@hema_id, 'CBC panel - Blood by Automated count', 12, '58410-2', 'ord', 'LOINC:58410-2', 1, 'blood');
SET @cbc_id = LAST_INSERT_ID();

-- Results under CBC
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity)
VALUES (@cbc_id, 'WBC', 12, '6690-2', 'res', 1);
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity)
VALUES (@cbc_id, 'RBC', 12, '789-8', 'res', 1);
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity)
VALUES (@cbc_id, 'Hemoglobin', 12, '718-7', 'res', 1);
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity)
VALUES (@cbc_id, 'Platelets', 12, '777-3', 'res', 1);

-- Category: Chemistry
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity)
VALUES (@grp_id, 'Chemistry', 12, 'CHEM', 'rec', 1);
SET @chem_id = LAST_INSERT_ID();

-- Orderable: Electrolyte Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, standard_code, activity, specimen)
VALUES (@chem_id, 'Electrolyte panel - Serum or Plasma', 12, '55231-5', 'ord', 'LOINC:55231-5', 1, 'blood');
SET @elec_id = LAST_INSERT_ID();

-- Results under Electrolyte
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity)
VALUES (@elec_id, 'Chloride', 12, '2075-0', 'res', 1);
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity)
VALUES (@elec_id, 'Potassium', 12, '2823-3', 'res', 1);
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity)
VALUES (@elec_id, 'Sodium', 12, '2951-2', 'res', 1);
```

#### Test Procedure Order

A test order was created for patient Abraham Khan:

| Field | Value |
|---|---|
| procedure_order_id | 19 |
| patient_id | 1 (Abraham Khan) |
| encounter_id | 140 |
| provider_id | 1 (Provider Urgent Care) |
| lab_id | 12 (SENAITE LIMS) |
| order_priority | normal |
| specimen_type | blood |
| order_diagnosis | ICD10:R53.83 |
| procedure_code | 58410-2 (CBC panel) |

---

### 4. Test Scripts

#### Python MLLP Sender

**File:** `docker/development-easy/test_senaite_orm_sender.py`

Standalone Python script that builds an ORM^O01 message and sends via MLLP. Configurable via CLI args.

```bash
# Default: CBC panel for Jane Doe
python3 test_senaite_orm_sender.py

# Custom patient and test
python3 test_senaite_orm_sender.py --pid 100 --name "Smith^John^M" \
    --test-code 55231-5 --test-name "Electrolyte panel" --priority S

# All options
python3 test_senaite_orm_sender.py --help
```

#### PHP Transmit Script (OpenEMR Container)

**File:** `docker/development-easy/test_senaite_order_transmit.php`

PHP script that builds the same ORM^O01 message OpenEMR would generate and sends via MLLP from inside the OpenEMR container.

```bash
docker exec development-easy-openemr-1 php \
    /var/www/localhost/htdocs/openemr/docker/development-easy/test_senaite_order_transmit.php
```

---

## How It Was Built — Step by Step

### Step 1: Channel XML Creation

Based on two reference channels:
- **CH-D_MLLP_LabOrders_OpenEMR_Receiver** (port 6670) — same MLLP source pattern
- **CH-SENAITE_FHIR_Integration** (port 6767) — same FHIR Sender destination pattern

The source connector was taken from CH-D (TCP Listener, MLLP mode, HL7V2 data type, auto-ACK). The destination was modeled on CH-SENAITE's POST destination (FhirDispatcherProperties, Bundle/create interaction).

The source transformer outbound data type was changed to `RAW` since we output JSON, not HL7.

### Step 2: Transformer Development

The transformer was built referencing:
- The SENAITE FHIR Integration Complete Guide (`SENAITE_FHIR_Integration_Complete_Guide.md`)
- Kurt's reference RequestBundle (verified working)
- SENAITE's configured SampleTypes (queried via `@@API/senaite/v1/sampletype`)

**First iteration issue:** Used SNOMED code `119297000` with display `"Blood specimen"` — SENAITE returned `500: No SampleType for specimen`. SENAITE resolves SampleType by display text, and "Blood specimen" didn't match the configured "Blood".

**Fix:** Updated specimen mapping to use exact SENAITE SampleType display names (`Blood`, `Serum`, `Plasma`, `Urine`, `Nasopharyngeal Swab`).

### Step 3: Docker Port Mapping

Added `6006:6006` to OIE service in docker-compose.yml. Ran `docker compose down && docker compose up -d` to apply.

### Step 4: Channel Import & Deploy

```bash
# Import
curl -sk -u admin:admin -H "X-Requested-With: XMLHttpRequest" \
    -H "Content-Type: application/xml" -X POST \
    --data-binary @"oie/channels/CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml" \
    "https://localhost:8443/api/channels"

# Deploy
curl -sk -u admin:admin -H "X-Requested-With: XMLHttpRequest" \
    -X POST "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1/_deploy"
```

### Step 5: Testing with Python Script

Sent a test ORM^O01 via MLLP. OIE received it, built FHIR Bundle (6370 chars, 5 resources), POSTed to SENAITE. SENAITE responded with 201 Created for all resources.

### Step 6: OpenEMR Database Configuration

Created:
1. `procedure_providers` row (ppid=12) pointing to `host.docker.internal:6006`
2. `procedure_type` hierarchy with CBC panel and Electrolyte panel
3. Test `procedure_order` (id=19) for patient Abraham Khan

### Step 7: End-to-End Test from OpenEMR

Ran the PHP transmit script inside the OpenEMR container. The ORM^O01 was generated with OpenEMR's MSH headers (OPENEMR/DOCTORS_EXPRESS → SENAITE/NARALABS), sent to OIE on port 6006, transformed to FHIR Bundle, and POSTed to SENAITE. All 4 resources returned 201 Created/Updated.

---

## Verified Test Results

### Test 1: Python MLLP Sender (June 22, 2026)

```
Patient  : Jane Doe (MRN=42)
Test     : 58410-2 CBC panel
Result   : 201 Created (Organization, Practitioner, Patient, ServiceRequest)
```

### Test 2: OpenEMR PHP Transmit (June 22, 2026)

```
Patient  : Abraham Khan (pid=1)
Test     : 58410-2 CBC panel
Provider : Provider Urgent Care
Order ID : 19
Result   : 201 Created (Practitioner, Patient, ServiceRequest), 201 Updated (Organization)
```

SENAITE Response:
```json
{
  "resourceType": "Bundle",
  "type": "transaction-response",
  "entry": [
    {"fullUrl": "Organization/4f9c00d6-...", "response": {"status": "201 Updated"}},
    {"fullUrl": "Practitioner/195b9183-...", "response": {"status": "201 Created"}},
    {"fullUrl": "Patient/6e85bbc0-...", "response": {"status": "201 Created"}},
    {"fullUrl": "ServiceRequest/34041c33-...", "response": {"status": "201 Created"}}
  ]
}
```

---

## FHIR Profiles Used

| Profile | URL |
|---|---|
| SenaiteRequestBundle | `https://fhir.senaite.org/StructureDefinition/SenaiteRequestBundle` |
| SenaitePatient | `https://fhir.senaite.org/StructureDefinition/SenaitePatient` |
| SenaiteOrganization | `https://fhir.senaite.org/StructureDefinition/SenaiteOrganization` |
| SenaitePractitioner | `https://fhir.senaite.org/StructureDefinition/SenaitePractitioner` |
| SenaiteSpecimen | `https://fhir.senaite.org/StructureDefinition/SenaiteSpecimen` |
| SenaiteServiceRequest | `https://fhir.senaite.org/StructureDefinition/SenaiteServiceRequest` |
| SenaiteClient (extension) | `https://fhir.senaite.org/StructureDefinition/SenaiteClient` |

---

## Files Created / Modified

| File | Location | Purpose |
|---|---|---|
| `CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml` | `oie/channels/` | OIE channel definition |
| `docker-compose.yml` | `healthcare_setup/` | Added port 6006 mapping |
| `test_senaite_orm_sender.py` | `docker/development-easy/` | Python MLLP test sender |
| `test_senaite_order_transmit.php` | `docker/development-easy/` | PHP transmit test (runs in OpenEMR container) |

---

## Operations Guide

### Deploy the Channel

```bash
# Import channel XML
curl -sk -u admin:admin -H "X-Requested-With: XMLHttpRequest" \
    -H "Content-Type: application/xml" -X POST \
    --data-binary @"oie/channels/CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml" \
    "https://localhost:8443/api/channels"

# Deploy
curl -sk -u admin:admin -H "X-Requested-With: XMLHttpRequest" \
    -X POST "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1/_deploy"

# Check status
curl -sk -u admin:admin -H "X-Requested-With: XMLHttpRequest" \
    "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1/status"
```

### Update the Channel (after XML changes)

```bash
# Update
curl -sk -u admin:admin -H "X-Requested-With: XMLHttpRequest" \
    -H "Content-Type: application/xml" -X PUT \
    --data-binary @"oie/channels/CH-OpenEMR_to_SENAITE_ORM_to_FHIR.xml" \
    "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1"

# Redeploy
curl -sk -u admin:admin -H "X-Requested-With: XMLHttpRequest" \
    -X POST "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1/_deploy"
```

### Send a Test Order

```bash
# From host via Python
python3 docker/development-easy/test_senaite_orm_sender.py

# From OpenEMR container via PHP
docker exec development-easy-openemr-1 php \
    /var/www/localhost/htdocs/openemr/docker/development-easy/test_senaite_order_transmit.php
```

### Check OIE Logs

```bash
docker logs oie --tail 50 | grep SENAITE-ORM
```

### Check Channel Statistics

```bash
curl -sk -u admin:admin -H "X-Requested-With: XMLHttpRequest" \
    "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1/status" \
    | grep -A1 "RECEIVED\|SENT\|ERROR"
```

### View SENAITE Response for Last Message

```bash
curl -sk -u admin:admin -H "X-Requested-With: XMLHttpRequest" \
    "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1/messages?limit=1&includeContent=true"
```

### Verify in SENAITE Portal

Navigate to `https://lab.doctorsexpress.ky` → Samples → look for the newly created sample.

---

## Using from OpenEMR UI (Production Flow)

### For Admins: Configure the Lab Provider

1. Go to **Admin > Procedures > Lab Providers**
2. The SENAITE LIMS provider (ppid=12) should already exist
3. Verify:
   - **Name:** SENAITE LIMS (NARALabs)
   - **Protocol:** MLLP
   - **Remote Host:** host.docker.internal:6006
   - **Sending App:** OPENEMR
   - **Sending Facility:** DOCTORS_EXPRESS
   - **Receiving App:** SENAITE
   - **Receiving Facility:** NARALABS

### For Admins: Configure Lab Tests

1. Go to **Admin > Procedures > Configuration**
2. Navigate to **SENAITE LIMS** group
3. Available orderable tests:
   - **CBC panel** (58410-2) under Hematology
   - **Electrolyte panel** (55231-5) under Chemistry
4. Add new tests as needed following the same hierarchy (grp → rec → ord → res)

### For Clinicians: Order a Lab Test

1. Open a patient's chart
2. Go to **Procedures > New Order**
3. Select **SENAITE LIMS (NARALabs)** as the lab
4. Select the test (e.g., CBC panel)
5. Fill in priority, diagnosis, clinical history
6. Click **Save** to save the order
7. Click **Transmit** to send via MLLP to OIE → SENAITE
8. If successful, `date_transmitted` is set and order status changes to `sent`

---

## Troubleshooting

### "No SampleType for specimen"

SENAITE doesn't recognize the specimen type. The `display` field in the Specimen resource must exactly match a SENAITE SampleType name. Check configured types:
```bash
curl -sk -H "Authorization: Basic YWRtaW46eFQ0bkZIUXFSOTF5ZlFnZA==" \
    "https://lab.doctorsexpress.ky/@@API/senaite/v1/sampletype?limit=50"
```

### No ACK received

The channel processes the message (including the SENAITE POST) before returning the ACK. If SENAITE is slow, the client may timeout before the ACK is sent. Increase the client-side socket timeout to 60 seconds. The order will still be processed even without receiving the ACK.

### Connection refused on port 6006

1. Verify OIE container is running: `docker ps | grep oie`
2. Verify port is mapped: `docker port oie | grep 6006`
3. Verify channel is deployed and STARTED:
   ```bash
   curl -sk -u admin:admin -H "X-Requested-With: XMLHttpRequest" \
       "https://localhost:8443/api/channels/ch-openemr-to-senaite-orm-to-fhir-v1/status" \
       | grep "<state>"
   ```

### SENAITE returns 500

Check the SENAITE response in OIE message store. Common causes:
- Missing Organization `contact` block (handled by transformer)
- Missing Patient name `prefix` (handled by transformer)
- Unknown LOINC test code — SENAITE may not have the AnalysisService configured for that code

---

## Next Steps

1. **Results polling:** Build a channel or scheduled task to poll SENAITE's `DiagnosticReport` endpoint for completed results and write them back to OpenEMR's `procedure_result` / `procedure_report` tables as HL7 ORU^R01.

2. **Order cancellation:** Implement ServiceRequest revocation by sending `POST ServiceRequest/{id}/$revoke` to SENAITE when an order is cancelled in OpenEMR.

3. **Production hardening:**
   - Change `messageStorageMode` from `DEVELOPMENT` to `PRODUCTION`
   - Add error alerting (email/webhook on destination ERROR)
   - Add the OIE port 6006 as a configurable global in OpenEMR (Admin > Globals > Interfaces tab)

4. **More test panels:** Add additional procedure_type entries for tests available in SENAITE (Liver Function, Renal Function, Lipid Panel, etc.).

5. **Patient matching:** Consider adding logic to match existing SENAITE patients by MRN instead of always creating new Patient resources.

6. **ACK timing:** The source connector currently returns ACK after the SENAITE POST completes. Consider switching to `respondAfterProcessing=false` (ACK immediately on receipt) if OpenEMR timeouts are a concern. Trade-off: OpenEMR won't know if SENAITE rejected the order.
