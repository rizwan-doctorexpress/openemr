# FHIR Appointment POST Search (`_search`) — Implementation Documentation

**Date:** April 6, 2026
**Branch:** `fhir-appointment-search`
**Depends On:** FHIR Appointment CRUD Implementation (see `FHIR_Appointment_CRUD_Implementation.md`)

---

## Table of Contents

1. [Overview](#overview)
2. [Problem & Solution](#problem--solution)
3. [Architecture & Flow](#architecture--flow)
4. [Echelon Request Format](#echelon-request-format)
5. [Files Modified](#files-modified)
6. [OpenEMR Changes — Detailed](#openemr-changes--detailed)
7. [OIE Channel Changes — Detailed](#oie-channel-changes--detailed)
8. [Field Mapping (Echelon to FHIR)](#field-mapping-echelon-to-fhir)
9. [API Reference](#api-reference)
10. [Testing](#testing)
11. [Bugs Found & Fixed](#bugs-found--fixed)
12. [Postman Collection](#postman-collection)

---

## Overview

Echelon needs to search appointments by **patient UUIDs**, **date range**, and **location** via a single POST endpoint. The standard FHIR approach (`GET` with query params) has a URL length limit (~8000 chars), which breaks when searching for many patients at once.

This implementation adds `POST /fhir/Appointment/_search` support that keeps all search parameters in the **request body** — no URL length limit, even with hundreds of patient UUIDs.

---

## Problem & Solution

### The Problem

1. **URL length limit** — Searching 100+ patient UUIDs via GET query params produces a URL of ~4000+ chars, risking server rejection at the ~8000 char limit.
2. **Mirth FHIR Sender validation** — Mirth's FHIR Sender connector silently rejects any POST body that isn't a valid FHIR resource. A plain JSON search params body like `{"patient":"uuid1"}` is not a FHIR resource, so Mirth drops it and returns an empty response.

### The Solution

Use the FHIR **`Parameters`** resource — a standard FHIR resource type designed to carry arbitrary named parameters. Since it IS a valid FHIR resource, Mirth's FHIR Sender accepts it.

**Flow:**
```
Echelon sends simple JSON body
    ↓
OIE (Mirth) converts to FHIR Parameters resource
    ↓
POST to OpenEMR via FHIR Sender (body stays in POST, no URL limit)
    ↓
OpenEMR detects Parameters resource, extracts search params
    ↓
Runs standard FHIR search, returns Bundle
```

---

## Architecture & Flow

### End-to-End Flow

```
Echelon / Postman
    |
    |  POST /fhir/Appointment/_search
    |  Body: {"patient_uuids": ["uuid1","uuid2"], "start_date": "2026-03-31", ...}
    |
    v
OIE (Mirth) — DEVSERVER_FHIR_Resource_CRUD channel (port 7069)
    |
    |  Source Transformer:
    |    1. Detects _search POST
    |    2. Parses Echelon JSON body
    |    3. Converts to FHIR Parameters resource:
    |       {"resourceType":"Parameters","parameter":[{"name":"patient","valueString":"uuid1,uuid2"}, ...]}
    |    4. Keeps method as POST, routes to d2-POST destination
    |    5. Gets OAuth token
    |
    v
d2-POST (FHIR Sender) → POST to OpenEMR
    |
    |  POST http://host.docker.internal:8300/apis/default/fhir/Appointment/_search
    |  Body: FHIR Parameters resource (valid FHIR resource — FHIR Sender accepts it)
    |
    v
OpenEMR — HttpRestRouteHandler::normalizeFhirSearchRequest()
    |
    |  1. Detects _search POST
    |  2. Reads request body
    |  3. Detects resourceType === "Parameters"
    |  4. Extracts search params from parameter[] array
    |  5. Converts to internal query params (same as GET search)
    |
    v
FhirAppointmentService::getAll()
    |
    |  Runs search with filters: patient, date (ge/le), location
    |  All filtering at database level (SQL WHERE clauses)
    |
    v
Returns FHIR Bundle with matching Appointments
```

---

## Echelon Request Format

```http
POST /fhir/Appointment/_search
Content-Type: application/json

{
    "patient_uuids": ["uuid1", "uuid2", "uuid3"],
    "start_date": "2026-03-01",
    "end_date": "2026-03-31",
    "location": "facility-uuid"
}
```

**All fields are optional.** Empty body `{}` returns all appointments.

| Field | Type | Description |
|-------|------|-------------|
| `patient_uuids` | `string[]` | Array of patient UUIDs (no limit on count) |
| `start_date` | `string` | Start of date range (YYYY-MM-DD), maps to FHIR `date=ge{value}` |
| `end_date` | `string` | End of date range (YYYY-MM-DD), maps to FHIR `date=le{value}` |
| `location` | `string` | Facility UUID, maps to FHIR `location={value}` |

---

## Files Modified

### OpenEMR (3 files)

| File | Change |
|------|--------|
| `src/Common/Http/HttpRestRouteHandler.php` | Added FHIR Parameters resource parsing in `normalizeFhirSearchRequest()` |
| `src/Services/Search/FHIRSearchFieldFactory.php` | Fixed AND/OR bug for date range queries |
| `src/Services/FHIR/FhirAppointmentService.php` | Added `location` search parameter |

### OIE / Mirth (1 file)

| File | Change |
|------|--------|
| `DEVSERVER_FHIR_Resource_CRUD.xml` | Source transformer: `_search` POST → FHIR Parameters resource conversion |

### Postman (1 file)

| File | Description |
|------|-------------|
| `FHIR_Appointment_Search_Tests.postman_collection.json` | 10 test requests for all search combinations |

---

## OpenEMR Changes — Detailed

### 1. HttpRestRouteHandler.php — Parameters Resource Parsing

**File:** `src/Common/Http/HttpRestRouteHandler.php`
**Method:** `normalizeFhirSearchRequest()`

Added support for three body formats in `_search` requests:

1. **FHIR Parameters resource** (new — used by OIE)
2. **Flat JSON** (existing — added in previous session)
3. **Form-urlencoded** (existing — standard FHIR `_search`)

The Parameters resource detection:

```php
if (isset($jsonBody['resourceType']) && $jsonBody['resourceType'] === 'Parameters' && isset($jsonBody['parameter'])) {
    $searchParams = [];
    foreach ($jsonBody['parameter'] as $param) {
        if (!isset($param['name'])) {
            continue;
        }
        $name = $param['name'];
        // Extract value from any FHIR value[x] field
        $val = $param['valueString']
            ?? $param['valueDate']
            ?? $param['valueDateTime']
            ?? $param['valueReference']
            ?? $param['valueInteger'] ?? null;
        if ($val === null) {
            continue;
        }
        // Support repeated params (e.g. multiple date entries become an array)
        if (isset($searchParams[$name])) {
            $searchParams[$name] = is_array($searchParams[$name]) ? $searchParams[$name] : [$searchParams[$name]];
            $searchParams[$name][] = $val;
        } else {
            $searchParams[$name] = $val;
        }
    }
    $jsonBody = $searchParams;
}
```

**Key points:**
- Generic — works for ANY resource type's `_search`, not just Appointment
- Supports all FHIR value types: `valueString`, `valueDate`, `valueDateTime`, `valueReference`, `valueInteger`
- Supports repeated parameter names (e.g., two `date` entries become an array for AND logic)
- Uses `getRequestBody()` instead of `php://input` because the HttpRestRequest constructor already consumed the input stream

### 2. FHIRSearchFieldFactory.php — AND/OR Fix for Date Ranges

**File:** `src/Services/Search/FHIRSearchFieldFactory.php`
**Method:** `buildSearchField()`

**Bug:** Date range queries like `date=ge2026-03-31&date=le2026-03-31` were being treated as OR conditions instead of AND. This is because when values arrive as a PHP array (from repeated query params), they should be AND. When values are comma-separated in a single string, they should be OR.

**Fix:** Added `$isAndValues` flag before the comma-split logic:

```php
// FHIR: repeated query params (array) = AND, comma-separated (string) = OR
$isAndValues = is_array($fhirSearchValues);
if (is_string($fhirSearchValues) && strpos($fhirSearchValues, ',') !== false) {
    $fhirSearchValues = explode(',', $fhirSearchValues);
}
```

Then passed to DateSearchField constructor:

```php
return new DateSearchField($fieldName, $fhirSearchValues, DateSearchField::DATE_TYPE_DATE, $isAndValues);
```

### 3. FhirAppointmentService.php — Location Search Parameter

**File:** `src/Services/FHIR/FhirAppointmentService.php`
**Method:** `loadSearchParameters()`

Added one line to register the `location` search parameter:

```php
'location' => new FhirSearchParameterDefinition('location', SearchFieldType::REFERENCE, [new ServiceField('f1_map.uuid', ServiceField::TYPE_UUID)]),
```

This maps the FHIR `location` search parameter to the `f1_map.uuid` column (facility UUID joined via the appointment's `pc_facility` field). Same pattern as existing `patient` and `practitioner` params.

---

## OIE Channel Changes — Detailed

### Source Transformer — `_search` Handler

When a `POST _search` request is detected, the source transformer:

1. **Parses** Echelon's JSON body
2. **Converts** each field to a FHIR Parameters resource entry
3. **Sets** the body to the Parameters JSON (valid FHIR resource)
4. **Keeps** the method as POST so d2-POST fires

```javascript
var isSearchPost = (requestMethod == 'POST' && (requestURI.indexOf('/_search') > -1 || fhirInteraction == 'FHIR_SEARCH_TYPE'));
if (isSearchPost) {
    var params = [];
    if (bodyStr.length > 0) {
        try {
            var bodyJson = JSON.parse(bodyStr);
            if (bodyJson.patient_uuids && bodyJson.patient_uuids.length > 0) {
                params.push({name: 'patient', valueString: bodyJson.patient_uuids.join(',')});
            }
            if (bodyJson.start_date) { params.push({name: 'date', valueString: 'ge' + bodyJson.start_date}); }
            if (bodyJson.end_date) { params.push({name: 'date', valueString: 'le' + bodyJson.end_date}); }
            if (bodyJson.location) { params.push({name: 'location', valueString: bodyJson.location}); }
        } catch(parseErr) {
            logger.error('[DEVSRV-FHIR] _search parse error: ' + parseErr);
        }
    }
    var fhirParams = {resourceType: 'Parameters', parameter: params};
    destinationPath = resourcePath + '/_search';
    channelMap.put('requestBody', JSON.stringify(fhirParams));
}
```

**Example transformation:**

Echelon sends:
```json
{
    "patient_uuids": ["uuid1", "uuid2"],
    "start_date": "2026-03-31",
    "end_date": "2026-03-31"
}
```

OIE converts to:
```json
{
    "resourceType": "Parameters",
    "parameter": [
        {"name": "patient", "valueString": "uuid1,uuid2"},
        {"name": "date", "valueString": "ge2026-03-31"},
        {"name": "date", "valueString": "le2026-03-31"}
    ]
}
```

---

## Field Mapping (Echelon to FHIR)

| Echelon Field | FHIR Parameters Entry | FHIR Search Param | Notes |
|---------------|----------------------|-------------------|-------|
| `patient_uuids` | `{name: "patient", valueString: "uuid1,uuid2"}` | `patient=uuid1,uuid2` | Comma-joined = OR (find appointments for ANY of these patients) |
| `start_date` | `{name: "date", valueString: "ge2026-03-31"}` | `date=ge2026-03-31` | Greater-than-or-equal prefix |
| `end_date` | `{name: "date", valueString: "le2026-03-31"}` | `date=le2026-03-31` | Less-than-or-equal prefix |
| `location` | `{name: "location", valueString: "facility-uuid"}` | `location=facility-uuid` | Facility UUID reference |

**Date range logic:** Two separate `date` parameter entries create an AND condition (appointments on or after start AND on or before end).

**Patient UUIDs:** Comma-separated in a single `patient` parameter creates an OR condition (appointments for patient A OR patient B).

---

## API Reference

### POST `_search` — Search Appointments

**Endpoint:** `POST /fhir/Appointment/_search`
**Port:** 7069 (via OIE) or 8300 (direct to OpenEMR)
**Content-Type:** `application/json`

#### Request Body (Echelon format — via OIE)

```json
{
    "patient_uuids": ["a16ebb6f-ac60-40ef-be38-1e9e86887965"],
    "start_date": "2026-03-31",
    "end_date": "2026-03-31",
    "location": "a1602d77-6383-4dd4-9161-bc2be3214cf5"
}
```

#### Request Body (FHIR Parameters — direct to OpenEMR)

```json
{
    "resourceType": "Parameters",
    "parameter": [
        {"name": "patient", "valueString": "a16ebb6f-ac60-40ef-be38-1e9e86887965"},
        {"name": "date", "valueString": "ge2026-03-31"},
        {"name": "date", "valueString": "le2026-03-31"},
        {"name": "location", "valueString": "a1602d77-6383-4dd4-9161-bc2be3214cf5"}
    ]
}
```

#### Response (FHIR Bundle)

```json
{
    "resourceType": "Bundle",
    "type": "collection",
    "total": 2,
    "entry": [
        {
            "resource": {
                "resourceType": "Appointment",
                "id": "a16ebd3f-d69a-4b50-a725-cf31f5297c9b",
                "status": "proposed",
                "start": "2026-03-31T15:00:00+00:00",
                "end": "2026-03-31T15:15:00+00:00",
                "contained": [
                    {"resourceType": "Patient", "name": [{"family": "Hameed", "given": ["Rizwan"]}]},
                    {"resourceType": "Practitioner", "name": [{"family": "Urgent Care", "given": ["Provider"]}]},
                    {"resourceType": "Location", "name": "Doctors Express"}
                ],
                "participant": [
                    {"actor": {"reference": "Patient/uuid", "display": "Rizwan Hameed"}, "status": "accepted"},
                    {"actor": {"reference": "Practitioner/uuid", "display": "Provider Urgent Care"}, "status": "accepted"},
                    {"actor": {"reference": "Location/uuid", "display": "Doctors Express"}, "status": "accepted"}
                ]
            }
        }
    ]
}
```

---

## Testing

### Test Results (Local — April 6, 2026)

| Test | Body | Result |
|------|------|--------|
| All appointments | `{}` | 10 appointments returned |
| Date range | `{"start_date":"2026-03-31","end_date":"2026-03-31"}` | 3 appointments |
| Single patient | `{"patient_uuids":["a16ebb6f-..."]}` | 3 appointments (Rizwan Hameed) |
| Multiple patients | `{"patient_uuids":["uuid1","uuid2"]}` | Combined results |
| Patient + date | `{"patient_uuids":["..."],"start_date":"2026-03-31","end_date":"2026-03-31"}` | 2 appointments |
| Start date only | `{"start_date":"2026-03-31"}` | Appointments from that date onward |
| Regular GET (verify CRUD) | `GET /fhir/Appointment` | 10 appointments |
| Regular GET single | `GET /fhir/Appointment/:uuid` | Single appointment returned |

### curl Examples

**Search by date range:**
```bash
curl -X POST "http://localhost:7069/fhir/Appointment/_search" \
  -H "Content-Type: application/json" \
  -d '{"start_date":"2026-03-31","end_date":"2026-03-31"}'
```

**Search by patient UUIDs:**
```bash
curl -X POST "http://localhost:7069/fhir/Appointment/_search" \
  -H "Content-Type: application/json" \
  -d '{"patient_uuids":["a16ebb6f-ac60-40ef-be38-1e9e86887965"]}'
```

**Search with all filters:**
```bash
curl -X POST "http://localhost:7069/fhir/Appointment/_search" \
  -H "Content-Type: application/json" \
  -d '{"patient_uuids":["a16ebb6f-ac60-40ef-be38-1e9e86887965"],"start_date":"2026-03-01","end_date":"2026-04-30","location":"a1602d77-6383-4dd4-9161-bc2be3214cf5"}'
```

---

## Bugs Found & Fixed

### 1. Mirth FHIR Sender Silently Rejects Non-FHIR Bodies

**Symptom:** `POST _search` through Mirth returned HTTP 200 with 0 bytes (empty body). No error in logs.

**Root Cause:** Mirth's FHIR Sender connector (`FhirDispatcherProperties`) validates the POST body as a FHIR resource before sending. A plain JSON body like `{"date":["ge2026-04-10"]}` is not a valid FHIR resource, so the FHIR Sender silently drops the request.

**Fix:** Wrap search params in a FHIR `Parameters` resource — a standard FHIR resource type designed for this purpose. The FHIR Sender accepts it because it IS a valid FHIR resource.

### 2. Date Range AND/OR Bug

**Symptom:** `date=ge2026-03-31&date=le2026-03-31` returned too many results — was using OR instead of AND.

**Root Cause:** `FHIRSearchFieldFactory::buildSearchField()` always passed `false` (OR) to `DateSearchField` constructor. In FHIR, repeated query params (array) should be AND, while comma-separated values in a single param should be OR.

**Fix:** Added `$isAndValues = is_array($fhirSearchValues)` check before the comma-split logic, then passed `$isAndValues` to `DateSearchField` constructor.

### 3. `php://input` Already Consumed

**Symptom:** `_search` POST body was always empty when read in `normalizeFhirSearchRequest()`.

**Root Cause:** `php://input` can only be read once. The `HttpRestRequest` constructor already consumed it.

**Fix:** Use `$dispatchRestRequest->getRequestBody()` instead of `file_get_contents("php://input")`.

### 4. Mirth Script Size Limit

**Symptom:** Channel deployment failed with `'try' without 'catch' or 'finally'` JavaScript compile error.

**Root Cause:** Mirth has an internal script size limit (~8000-10000 chars). Scripts exceeding this get truncated during import, breaking syntax.

**Fix:** Condensed the source transformer script — removed verbose comments and debug logging to stay under the limit.

---

## Postman Collection

**File:** `FHIR_Appointment_Search_Tests.postman_collection.json` (on Desktop)

Import in Postman via **File → Import**. Contains:

**_search Tests (8 requests):**
1. Search All Appointments (empty body)
2. Search by Date Range
3. Search by Patient UUID (single)
4. Search by Multiple Patient UUIDs
5. Search by Patient + Date Range
6. Search by Location
7. Search All Filters Combined
8. Search by Start Date Only (open-ended)

**Regular CRUD (2 requests):**
9. GET All Appointments
10. GET Single Appointment
