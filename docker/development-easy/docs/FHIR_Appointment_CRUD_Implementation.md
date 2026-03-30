# FHIR Appointment CRUD — Full Implementation Documentation

**Date:** March 26, 2026
**Branch:** `pmp-dev`
**Milestone:** FHIR Appointment CRUD (Create, Read, Update, Delete)

---

## Table of Contents

1. [Overview](#overview)
2. [What Was Implemented](#what-was-implemented)
3. [Architecture & Flow](#architecture--flow)
4. [Files Modified](#files-modified)
5. [Step-by-Step Implementation Details](#step-by-step-implementation-details)
6. [FHIR Status Mapping](#fhir-status-mapping)
7. [OIE Channel](#oie-channel)
8. [OAuth Client Registration](#oauth-client-registration)
9. [API Reference](#api-reference)
10. [Testing](#testing)
11. [Bugs Found & Fixed During Implementation](#bugs-found--fixed-during-implementation)
12. [Reference UUIDs (Dev Environment)](#reference-uuids-dev-environment)

---

## Overview

OpenEMR previously only supported **FHIR GET** for Appointments (read and search). The standard REST API had GET, POST, and DELETE but no PUT (update).

This implementation adds **full CRUD** support across both APIs:

| Operation | Standard REST API | FHIR API |
|-----------|------------------|----------|
| **Create** | `POST /api/patient/:pid/appointment` (existing) | `POST /fhir/Appointment` (NEW) |
| **Read** | `GET /api/appointment/:eid` (existing) | `GET /fhir/Appointment/:uuid` (existing) |
| **Update** | `PUT /api/patient/:pid/appointment/:eid` (NEW) | `PUT /fhir/Appointment/:uuid` (NEW) |
| **Delete** | `DELETE /api/patient/:pid/appointment/:eid` (existing) | `DELETE /fhir/Appointment/:uuid` (NEW) |

An OIE (Mirth) channel was also created to proxy all FHIR CRUD operations through an integration engine, handling OAuth authentication internally.

---

## What Was Implemented

### Backend (OpenEMR PHP)

1. **AppointmentService** — Added `update()` and `getAppointmentByUuid()` methods
2. **AppointmentRestController** — Added `put()` method for standard REST API
3. **FhirAppointmentService** — Replaced empty trait stubs with full implementations:
   - `parseFhirResource()` — FHIR-to-OpenEMR field mapping
   - `insertOpenEMRRecord()` — Create with defaults and FHIR response conversion
   - `updateOpenEMRRecord()` — UUID resolution and update
   - 5 helper methods for resolving references and mapping values
4. **FhirAppointmentRestController** — Added `post()`, `patch()`, and `delete()` methods
5. **Route Registration** — 4 new routes in `_rest_routes.inc.php`

### Integration (OIE/Mirth)

6. **OIE Channel** — `DEV_FHIR_Appointment_CRUD.xml` — Single FHIR Listener + 4 FHIR Sender destinations (GET/POST/PUT/DELETE)
7. **OAuth Client** — Registered via OpenEMR's dynamic client registration endpoint
8. **Postman Collection** — `DEV_FHIR_Appointment_CRUD_Postman.json` with all CRUD requests for both OIE and direct paths

---

## Architecture & Flow

### Direct FHIR API Flow

```
Postman/Client
    |
    v
OpenEMR FHIR API (port 8300/9300)
    |
    v
FhirAppointmentRestController
    |  post() / patch() / delete() / getOne() / getAll()
    v
FhirServiceBase (template pattern)
    |  insert() calls parseFhirResource() then insertOpenEMRRecord()
    |  update() calls parseFhirResource() then updateOpenEMRRecord() then parseOpenEMRRecord()
    v
FhirAppointmentService
    |  parseFhirResource()    — FHIR Appointment -> OpenEMR array
    |  insertOpenEMRRecord()  — calls AppointmentService::insert()
    |  updateOpenEMRRecord()  — resolves UUID, calls AppointmentService::update()
    v
AppointmentService
    |  insert() / update() / deleteAppointmentRecord() / getAppointmentByUuid()
    v
MySQL (openemr_postcalendar_events table)
```

### OIE Channel Flow

```
Postman/Client
    |
    v
OIE FHIR Listener (port 7069, /fhir context)
    |  Source transformer: extracts method, path, body; fetches OAuth token
    |
    +-- d1: FHIR Sender GET    (filter: httpMethod == 'GET')
    +-- d2: FHIR Sender POST   (filter: httpMethod == 'POST')
    +-- d3: FHIR Sender PUT    (filter: httpMethod == 'PUT')
    +-- d4: FHIR Sender DELETE  (filter: httpMethod == 'DELETE')
    |
    v
OpenEMR FHIR API (http://host.docker.internal:8300/apis/default/fhir)
    |
    v  (postprocessing script routes active destination response back to source)
    |
Response returned to client
```

---

## Files Modified

### OpenEMR Core (PHP)

| File | Change |
|------|--------|
| `src/Services/AppointmentService.php` | Added `update($eid, $data)` at line 354, `getAppointmentByUuid($uuid)` at line 405 |
| `src/RestControllers/AppointmentRestController.php` | Added `put($pid, $eid, $data)` at line 82 |
| `src/Services/FHIR/FhirAppointmentService.php` | Removed `FhirServiceBaseEmptyTrait`, added `parseFhirResource()`, `insertOpenEMRRecord()`, `updateOpenEMRRecord()`, and 5 helper methods |
| `src/RestControllers/FHIR/FhirAppointmentRestController.php` | Added `post()`, `patch()`, `delete()` methods and new imports |
| `_rest_routes.inc.php` | Added 4 new routes (PUT REST, POST FHIR, PUT FHIR, DELETE FHIR) |

### OIE / Integration

| File | Description |
|------|-------------|
| `oie/channels/DEV_FHIR_Appointment_CRUD.xml` | Single OIE channel with FHIR Listener on port 7069, 4 FHIR Sender destinations |
| `oie/DEV_FHIR_Appointment_CRUD_Postman.json` | Postman collection with 12 requests across 2 folders |
| `docker-compose.yml` | Added port 7069 mapping for OIE container |

---

## Step-by-Step Implementation Details

### Step 1: AppointmentService — `update()` and `getAppointmentByUuid()`

**File:** `src/Services/AppointmentService.php`

#### `update($eid, $data)` (line 354)

- Verifies appointment exists via `getAppointment($eid)`
- Runs `validate($data)` (same validation rules as insert)
- Recalculates `pc_endTime` from `pc_startTime + pc_duration`
- Uses `BaseService::buildUpdateColumns($data)` to build the SET clause
- Executes `UPDATE openemr_postcalendar_events SET ... WHERE pc_eid = ?`
- Returns a `ProcessingResult` with the updated record

#### `getAppointmentByUuid($uuid)` (line 405)

- Converts UUID string to binary via `UuidRegistry::uuidToBytes()`
- Queries `SELECT pc_eid FROM openemr_postcalendar_events WHERE uuid = ?`
- Returns `pc_eid` or null

### Step 2: AppointmentRestController — `put()`

**File:** `src/RestControllers/AppointmentRestController.php`

#### `put($pid, $eid, $data)` (line 82)

- Sets `$data['pid'] = $pid`
- Validates via `appointmentService->validate($data)`
- Calls `appointmentService->update($eid, $data)`
- Returns result via `RestControllerHelper::handleProcessingResult()`

### Step 3: FhirAppointmentService — Full FHIR Write Support

**File:** `src/Services/FHIR/FhirAppointmentService.php`

This was the largest change. The `FhirServiceBaseEmptyTrait` (which provided stub/no-op implementations) was removed and replaced with real implementations.

#### `parseFhirResource(FHIRDomainResource $fhirResource)` (line 279)

Converts a FHIR Appointment resource into an OpenEMR appointment record array. Handles **both** object and raw array forms since FHIRAppointment's constructor doesn't deeply hydrate nested objects.

**Field mappings:**

| FHIR Field | OpenEMR Field | Notes |
|------------|---------------|-------|
| `status` | `pc_apptstatus` | Via `mapFhirStatusToOpenEmr()` |
| `appointmentType.coding[0].code` | `pc_catid` | Via `resolveCalendarCategoryFromConstantId()` |
| `appointmentType.coding[0].display` | `pc_title` | Direct mapping |
| `start` | `pc_eventDate` + `pc_startTime` | DateTime parsed with timezone conversion, time format `H:i` |
| `minutesDuration` or `end - start` | `pc_duration` | Converted to seconds |
| `comment` | `pc_hometext` | Direct mapping |
| `participant[Patient]` | `pid` | Via `resolvePatientUuidToPid()` |
| `participant[Practitioner/Person]` | `pc_aid` | Via `resolvePractitionerUuidToId()` |
| `participant[Location]` | `pc_facility` + `pc_billing_location` | Via `resolveLocationUuidToFacilityId()` |

#### `insertOpenEMRRecord($openEmrRecord)` (line 412)

- Validates `pid` is present (Patient participant required for create)
- Sets sensible defaults for missing required fields:
  - `pc_catid` defaults to 5 (Office Visit)
  - `pc_title` defaults to "Office Visit"
  - `pc_apptstatus` defaults to `-` (none/proposed)
  - `pc_duration` defaults to 900 (15 minutes)
  - `pc_facility` defaults to first facility in database
- Calls `AppointmentService::insert($pid, $openEmrRecord)`
- Converts the raw result back to FHIR format via `parseOpenEMRRecord()`
- Returns `ProcessingResult` with FHIR Appointment resource

#### `updateOpenEMRRecord($fhirResourceId, $updatedOpenEMRRecord)` (line 470)

- Resolves UUID to `pc_eid` via `AppointmentService::getAppointmentByUuid()`
- Returns validation error if UUID not found
- Calls `AppointmentService::update($eid, $updatedOpenEMRRecord)`
- The base class (`FhirServiceBase::update()`) handles FHIR response conversion

#### Helper Methods

| Method | Line | Purpose |
|--------|------|---------|
| `mapFhirStatusToOpenEmr($fhirStatus)` | 486 | FHIR status string to OpenEMR code (see mapping table below) |
| `resolvePatientUuidToPid($uuid)` | 505 | `patient_data.uuid` -> `pid` |
| `resolvePractitionerUuidToId($uuid)` | 521 | `users.uuid` -> `users.id` |
| `resolveLocationUuidToFacilityId($uuid)` | 537 | `facility.uuid` -> `facility.id` (direct query) |
| `resolveCalendarCategoryFromConstantId($constantId)` | 553 | `openemr_postcalendar_categories.pc_constant_id` -> `pc_catid` |

### Step 4: FhirAppointmentRestController — POST, PATCH, DELETE

**File:** `src/RestControllers/FHIR/FhirAppointmentRestController.php`

**New imports added:**
- `OpenEMR\Common\Logging\SystemLogger`
- `OpenEMR\Services\AppointmentService`

#### `post($fhirJson)` (line 42)

- Validates input via `FhirValidationService`
- Constructs `FHIRAppointment` from JSON array
- Calls `fhirAppointmentService->insert($appointmentResource)` (via `FhirServiceBase`)
- Returns 201 on success, 400 on validation error

#### `patch($fhirId, $fhirJson)` (line 60)

- Validates input via `FhirValidationService`
- Constructs `FHIRAppointment` from JSON array
- Calls `fhirAppointmentService->update($fhirId, $appointmentResource)` (via `FhirServiceBase`)
- Returns 200 on success, 400 on validation error

#### `delete($fhirId)` (line 77)

- Resolves UUID to `pc_eid` via `AppointmentService::getAppointmentByUuid()`
- Returns 404 if appointment not found
- Calls `AppointmentService::deleteAppointmentRecord($eid)`
- Returns 200 on success, 500 on exception (with error logging)

### Step 5: Route Registration

**File:** `_rest_routes.inc.php`

| Route | Line | Handler |
|-------|------|---------|
| `PUT /api/patient/:pid/appointment/:eid` | 5338 | `AppointmentRestController->put($pid, $eid, $data)` |
| `POST /fhir/Appointment` | 7976 | `FhirAppointmentRestController->post($data)` |
| `PUT /fhir/Appointment/:uuid` | 7984 | `FhirAppointmentRestController->patch($uuid, $data)` |
| `DELETE /fhir/Appointment/:uuid` | 7992 | `FhirAppointmentRestController->delete($uuid)` |

All routes use `RestConfig::authorization_check("patients", "appt")` for access control.

---

## FHIR Status Mapping

| FHIR Status | OpenEMR Code | Meaning |
|-------------|-------------|---------|
| `proposed` | `-` | None |
| `pending` | `^` | Pending |
| `fulfilled` | `>` | Checked Out |
| `booked` | `*` | Confirmed |
| `cancelled` | `x` | Cancelled |
| `noshow` | `?` | No Show |
| `arrived` | `@` | Arrived |
| `checked-in` | `<` | In Exam Room |
| `waitlist` | `CALL` | Callback |

---

## OIE Channel

### Channel: `DEV_FHIR_Appointment_CRUD`

| Property | Value |
|----------|-------|
| Channel ID | `dev-fhir-appointment-crud` |
| Port | `7069` |
| Context Path | `/fhir` |
| FHIR Version | R4 |
| Source | FHIR Listener (JSON) |
| Target | `http://host.docker.internal:8300/apis/default/fhir` |

### Supported FHIR Interactions

- `FHIR_READ` — GET single resource
- `FHIR_VREAD` — GET versioned resource
- `FHIR_SEARCH_TYPE` — GET search/list
- `FHIR_CREATE` — POST create
- `FHIR_UPDATE` — PUT update
- `FHIR_DELETE` — DELETE remove

### Destinations

| Destination | MetaDataId | Method | Filter | Content |
|-------------|-----------|--------|--------|---------|
| d1: OpenEMR FHIR Appointment GET | 1 | GET | `httpMethod == 'GET'` | (none) |
| d2: OpenEMR FHIR Appointment POST | 2 | POST | `httpMethod == 'POST'` | `${requestBody}` |
| d3: OpenEMR FHIR Appointment PUT | 3 | PUT | `httpMethod == 'PUT'` | `${requestBody}` |
| d4: OpenEMR FHIR Appointment DELETE | 4 | DELETE | `httpMethod == 'DELETE'` | (none) |

### Source Transformer (OAuth Token Acquisition)

The source transformer runs on every incoming request and:
1. Extracts `requestURI`, `requestMethod`, FHIR resource type, and FHIR resource ID
2. Builds the `destinationPath` (e.g., `/Appointment/uuid-here`)
3. Captures `requestBody` for POST/PUT methods
4. Fetches an OAuth Bearer token from OpenEMR using the password grant:
   - Token URL: `http://host.docker.internal:8300/oauth2/default/token`
   - Grant type: `password`
   - User role: `users`
   - Credentials: admin/pass
5. Stores the token as `authHeader` channel variable (`Bearer <token>`)

### Postprocessing Script

Routes the active destination's response back to `d1` (the source response variable) so the FHIR Listener returns the correct response to the client.

---

## OAuth Client Registration

The OAuth client was registered via OpenEMR's dynamic client registration endpoint:

```
POST https://localhost:9300/oauth2/default/registration
```

| Property | Value |
|----------|-------|
| Client ID | `4wrqfEvclnHrwOf_HlA_E6_EsRdHnmfX70C3_VrFmnA` |
| Client Name | DEV OIE FHIR Appointment Channel |
| Grant Types | `password refresh_token` (updated from default `authorization_code`) |
| Scopes | `openid offline_access api:oemr api:fhir user/appointment.read user/appointment.write user/Appointment.read user/Appointment.write user/patient.read user/Patient.read user/Practitioner.read user/Location.read` |
| Confidential | Yes |
| Enabled | Yes (manually enabled after registration) |
| Token Endpoint Auth | `client_secret_post` |

**Important:** OpenEMR encrypts client secrets using `CryptoGen::encryptStandard()` (AES), not bcrypt. Secrets must be registered via the registration endpoint or GUI — they cannot be manually inserted into the database.

---

## API Reference

### FHIR Appointment Endpoints

#### POST /fhir/Appointment (Create)

```json
POST /apis/default/fhir/Appointment
Authorization: Bearer <token>
Content-Type: application/fhir+json

{
    "resourceType": "Appointment",
    "status": "proposed",
    "appointmentType": {
        "coding": [{
            "code": "office_visit",
            "display": "Office Visit"
        }]
    },
    "start": "2026-04-02T09:00:00+00:00",
    "end": "2026-04-02T09:15:00+00:00",
    "minutesDuration": 15,
    "comment": "New appointment",
    "participant": [
        {
            "actor": {
                "reference": "Patient/<patient-uuid>",
                "type": "Patient"
            },
            "status": "accepted"
        },
        {
            "type": [{"coding": [{"system": "http://terminology.hl7.org/CodeSystem/v3-ParticipationType", "code": "PPRF"}]}],
            "actor": {
                "reference": "Person/<practitioner-uuid>",
                "type": "Person"
            },
            "status": "accepted"
        },
        {
            "type": [{"coding": [{"system": "http://terminology.hl7.org/CodeSystem/v3-ParticipationType", "code": "LOC"}]}],
            "actor": {
                "reference": "Location/<facility-uuid>",
                "type": "Location"
            },
            "status": "accepted"
        }
    ]
}
```

**Response:** 201 Created with FHIR Appointment resource (includes generated `id` UUID)

#### PUT /fhir/Appointment/:uuid (Update)

Same payload as POST. Send the full resource with updated fields.

**Response:** 200 OK with updated FHIR Appointment resource

#### DELETE /fhir/Appointment/:uuid

```
DELETE /apis/default/fhir/Appointment/<uuid>
Authorization: Bearer <token>
```

**Response:** 200 OK `{"message": "Appointment deleted"}`

#### GET /fhir/Appointment/:uuid (Read)

```
GET /apis/default/fhir/Appointment/<uuid>
Authorization: Bearer <token>
Accept: application/fhir+json
```

**Response:** 200 OK with FHIR Appointment resource

#### GET /fhir/Appointment (Search)

```
GET /apis/default/fhir/Appointment
Authorization: Bearer <token>
Accept: application/fhir+json
```

**Response:** 200 OK with FHIR Bundle

### Standard REST Endpoint

#### PUT /api/patient/:pid/appointment/:eid (Update)

```json
PUT /apis/default/api/patient/1/appointment/5
Authorization: Bearer <token>
Content-Type: application/json

{
    "pc_catid": "5",
    "pc_title": "Office Visit",
    "pc_duration": "1800",
    "pc_hometext": "Updated notes",
    "pc_apptstatus": "*",
    "pc_eventDate": "2026-04-01",
    "pc_startTime": "10:00",
    "pc_facility": "3",
    "pc_billing_location": "3"
}
```

**Response:** 200 OK with updated record

---

## Testing

### Verified Test Results (Direct API)

| Test | Result |
|------|--------|
| FHIR GET all appointments | Bundle returned with total count |
| FHIR GET single appointment by UUID | FHIR Appointment resource returned |
| FHIR POST create appointment | 201 Created, FHIR resource with UUID returned |
| FHIR PUT update appointment (change status, time, comment) | 200 OK, updated FHIR resource returned |
| FHIR DELETE appointment | 200 OK, `{"message": "Appointment deleted"}` |
| FHIR GET after DELETE (verify gone) | 404 Not Found |
| OAuth password grant token retrieval | Token returned with correct scopes |
| Round-trip: POST -> GET -> PUT -> GET -> DELETE -> GET | All operations consistent |

### OIE Channel Verification

| Check | Result |
|-------|--------|
| Channel imported to OIE | 200 OK |
| Channel deployed | 204 (STARTED) |
| All 5 destinations present (source + GET/POST/PUT/DELETE) | Confirmed via API |

---

## Bugs Found & Fixed During Implementation

### 1. `parseFhirResource()` — Array vs Object Handling

**Problem:** `FHIRAppointment` constructor stores nested data (appointmentType, participant) as raw arrays, not hydrated FHIR objects. Calling `->getCoding()` on an array caused `Call to a member function getCoding() on array`.

**Fix:** Rewrote all property access to check `is_array()` first and handle both forms:
```php
$codings = is_array($appointmentType)
    ? ($appointmentType['coding'] ?? [])
    : (method_exists($appointmentType, 'getCoding') ? $appointmentType->getCoding() : []);
```

### 2. `resolveLocationUuidToFacilityId()` — Wrong Table Join

**Problem:** Original implementation joined through `uuid_mapping` table, but Location UUIDs in OpenEMR are stored directly on the `facility.uuid` column.

**Fix:** Changed from `JOIN uuid_mapping` to direct `SELECT id FROM facility WHERE uuid = ?`.

### 3. `insertOpenEMRRecord()` — Missing Required Fields

**Problem:** `AppointmentService::insert()` requires `pc_facility` to be non-null, but if the FHIR resource didn't include a Location participant, the insert would fail with `Column 'pc_facility' cannot be null`.

**Fix:** Added sensible defaults for all required fields (category, title, status, duration, facility) before calling insert.

### 4. `insertOpenEMRRecord()` — Raw Data Instead of FHIR Response

**Problem:** After insert, the raw OpenEMR record was returned instead of a FHIR Appointment resource.

**Fix:** Added `$this->parseOpenEMRRecord()` call to convert the result back to FHIR format before adding to ProcessingResult.

### 5. `pc_startTime` Format — Validation Failure

**Problem:** Time was formatted as `H:i:s` (8 chars) but OpenEMR validation expects 5 characters (`H:i`).

**Fix:** Changed `$startDateTime->format('H:i:s')` to `$startDateTime->format('H:i')`.

### 6. OIE Channel XML — Mismatched Closing Tags

**Problem:** Two `</outboundProperties>` sections were incorrectly closed as `</inboundProperties>`, causing XML parse errors during OIE import.

**Fix:** Corrected both closing tags to `</outboundProperties>`.

---

## Reference UUIDs (Dev Environment)

| Resource | UUID | OpenEMR ID |
|----------|------|-----------|
| Patient (Abraham Khan) | `a1605696-111b-4a15-8f99-95ee188ad7d8` | pid=1 |
| Practitioner/Person (admin) | `a1602d77-545f-4f63-9f1a-783e33a0965d` | users.id=1 |
| Location (Doctors Express) | `a16028ec-3d61-41f7-80f0-fa33b0e1c6df` | facility.id=3 |

### Appointment Categories (Dev)

| pc_catid | Name | Constant ID | Duration |
|----------|------|-------------|----------|
| 5 | Office Visit | `office_visit` | 900s (15min) |
| 9 | Established Patient | `established_patient` | 900s (15min) |
| 10 | New Patient | `new_patient` | 1800s (30min) |

---

## Postman Collection

**File:** `oie/DEV_FHIR_Appointment_CRUD_Postman.json`

### Folder 1: Via OIE Channel (port 7069)

No authentication needed — OIE handles OAuth internally.

| Request | Method |
|---------|--------|
| GET All Appointments | GET |
| GET Appointment by UUID | GET |
| POST Create Appointment | POST |
| PUT Update Appointment | PUT |
| DELETE Appointment | DELETE |

### Folder 2: Direct to OpenEMR (port 9300)

Requires OAuth token — run "Get OAuth Token" first.

| Request | Method |
|---------|--------|
| Get OAuth Token | POST |
| GET All Appointments (Direct) | GET |
| GET Appointment by UUID (Direct) | GET |
| POST Create Appointment (Direct) | POST |
| PUT Update Appointment (Direct) | PUT |
| DELETE Appointment (Direct) | DELETE |

**Auto-wiring:** POST requests automatically save the returned `appointment_uuid` to collection variables, so subsequent GET/PUT/DELETE requests use the correct UUID without manual copying.
