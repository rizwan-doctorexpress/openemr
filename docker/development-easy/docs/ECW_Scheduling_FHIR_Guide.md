# ECW Scheduling FHIR Channel — Complete Guide

## Overview

The **ECW_Scheduling_FHIR** channel is a Mirth Connect OIE channel that proxies scheduling requests from Echelon to the **healow FHIR Scheduling API** (eClinicalWorks pre-production environment). It supports searching schedules/slots, booking appointments, updating/rescheduling appointments, cancelling appointments, and retrieving tele-visit links.

**Channel file:** `ECW_Scheduling_FHIR.xml`

---

## Credentials & Environment

| Key | Value |
|-----|-------|
| **App Name** | DoctorsExpress Echelon Scheduling |
| **Practice Code** | `IFDECD` |
| **NPI** | `2002001597` |
| **Location ID** | `3` |
| **Proxy Base URL** | `https://azuhealow-preprod.healow.com/apps/fhir` |
| **Practice Code Param** | `practice_code=IFDECD` (query parameter on all requests) |
| **Scheduling Token** | `AA1.W4QVB2DN3QsEwi03tTVtYLYxUtmWQY2SC1y2wAhGMlRbT2NuQsuchh4dsFmjhIgaR2M6Y3aUE0vTBN7XtPXrUA6OCYyOSzobDvCaU05G2vjy6N21tfucwmVXR9JrC-LlFM3A9K7gKUvWjwzodHPqG1_T34Cnzj65Kr3LvF6b_BJWbxnD3nE9S09ww1LRPrq4` |
| **Auth Method** | Static Bearer token (no OAuth/JWT refresh needed) |
| **Rate Limit** | 100 calls per 60 seconds |
| **Max Slots Per Response** | 20 |
| **Schedule Search Horizon** | 180 days from entered date |
| **eCW Case Number** | #13438067 |

> **Token is static** — no programmatic refresh. If expired, get a new one from the healow dashboard.

---

## Channel Architecture

```
ECW_Scheduling_FHIR (FHIR Listener, port 7070)
|
+-- Source Filter: validateHttpApiKey() [reuses existing fhir_channel_api_key]
+-- Source Transformer:
|     - Extract requestMethod, requestURI, queryString from sourceMap
|     - Build healow target URL via proxy path /apps/fhir/{Resource}
|     - Set Bearer auth from configurationMap
|     - If PATCH/cancel: execute via Apache HttpClient in-script, store response
|
+-- d1 "healow GET"   Filter(method==GET)  --> FHIR Sender GET  --> healow
+-- d2 "healow POST"  Filter(method==POST) --> FHIR Sender POST --> healow
|
+-- Postprocessor (responseVariable=Postprocessor):
|     - If PATCH was handled: return stored PATCH response
|     - Else: return d1 or d2 response (whichever is not FILTERED)
|     - If no match: return OperationOutcome error
+-- Deploy Script: Log supported operations
+-- Undeploy Script: Log teardown
```

### Why FHIR Listener + FHIR Sender

- FHIR Listener provides structured sourceMap (`requestMethod`, `requestURI`, `queryString`, `fhirType`, `fhirInteraction`, `fhirId`)
- FHIR Sender handles GET and POST natively
- PATCH (appointment cancellation) is handled via scripted Apache HttpClient in the source transformer since FHIR Sender doesn't support PATCH as a method
- Client sends **PUT** with JSON Patch body to trigger cancel; source transformer detects it and makes the actual PATCH call to healow

### Channel Properties

| Property | Value |
|----------|-------|
| Channel ID | `ecw-scheduling-fhir-v1` |
| Channel Name | `ECW_Scheduling_FHIR` |
| Port | `7070` |
| Context Path | `/ecw/scheduling/fhir` |
| Response Variable | `Postprocessor` |
| Response Content-Type | `application/fhir+json` |
| Timeout | `90000` (90s — healow can be slow) |
| Data Types | FHIR JSON in/out |

### Credentials in Channel XML

The healow Bearer token and base URL are **hardcoded directly in the channel XML** (source transformer) — no configurationMap setup needed for these:

| Value | Location in XML |
|-------|----------------|
| `ecw_scheduling_token` | Source transformer, `var token = '...'` |
| `ecw_scheduling_base_url` | Source transformer, `var baseUrl = '...'` (proxy URL: `/apps/fhir`) |

> To update the token (e.g., if it expires), edit the channel XML and re-import/deploy.

Inbound API key auth reuses existing `fhir_channel_api_key` = `pmp-fhir-xK9mNqR7sLwJ4hYcB3n` from configurationMap (shared with other channels).

### URL Routing Logic

All requests go through the healow proxy URL. The proxy handles internal `/fhir/` vs `/dstu2/` routing:

| Inbound Request | healow Target URL | Notes |
|----------------|-------------------|-------|
| `GET /Schedule?...` | `/apps/fhir/Schedule?...&practice_code=IFDECD` | Schedule search |
| `GET /Slot?...` | `/apps/fhir/Slot?...&practice_code=IFDECD` | Slot search |
| `POST /Appointment` | `/apps/fhir/Appointment?practice_code=IFDECD` | Booking |
| `PUT /Appointment/{id}` (JSON Patch body) | `PATCH /apps/fhir/Appointment/{id}?practice_code=IFDECD` | Cancel — converted to PATCH |
| `GET /Appointment?...` | `/apps/fhir/Appointment?...&practice_code=IFDECD` | Tele-visit |

> **Note:** The direct API paths (`/apps/api/v1/fhir/IFDECD/fhir/` and `/dstu2/`) return 404 from outside the US. The proxy path (`/apps/fhir/`) works globally.

---

## healow API Reference

### Common Headers (sent to healow on all requests)

```
Authorization: Bearer {scheduling_token}
Content-Type: application/fhir+json
Accept: */*
```

---

### API 1: Schedule Search (GET)

Finds practitioner schedules for a given date.

**Inbound (Echelon → OIE):**
```
GET /ecw/scheduling/fhir/Schedule?actor={NPI}&actor.location={facilityId}&date=ge{YYYY-MM-DD}&type={visitTypeCode}&identifier=none&practice_code=IFDECD
```

**Outbound (OIE → healow):**
```
GET https://azuhealow-preprod.healow.com/apps/fhir/Schedule?...&practice_code=IFDECD
```

**Parameters:**

| Parameter | Required | Example | Notes |
|-----------|----------|---------|-------|
| `actor` | Yes | `2002001597` | Provider NPI |
| `actor.location` | Yes | `3` | Facility/Location ID |
| `date` | Yes | `ge2026-04-21` | `ge` = greater/equal, `gt` = greater than. Searches 180 days forward |
| `type` | No | `NP`, `none` | Visit type code mapped in EMR. Use `none` if no rules |
| `identifier` | No | `none` | Always `none` |
| `practice_code` | No | `IFDECD` | Practice code |

**Success Response (200):**
```json
{
  "resourceType": "Bundle",
  "type": "searchset",
  "total": 1,
  "entry": [{
    "resource": {
      "resourceType": "Schedule",
      "id": "3a8b83c1-e195-40c3-8fb9-23af511d1a95",
      "actor": { "reference": "2002001597" },
      "planningHorizon": {
        "start": "2026-04-21T00:00:00-05:00",
        "end": "2026-04-21T00:00:00-05:00"
      }
    }
  }]
}
```

> Save the `Schedule.id` — you need it for Slot Search (API 2).

---

### API 2: Slot Search (GET)

Finds available appointment slots within a schedule.

**Inbound:**
```
GET /ecw/scheduling/fhir/Slot?schedule={scheduleId}&slot-type={visitTypeCode}&_count={max}&start={paginationDatetime}&practice_code=IFDECD
```

**Outbound:**
```
GET https://azuhealow-preprod.healow.com/apps/fhir/Slot?...&practice_code=IFDECD
```

**Parameters:**

| Parameter | Required | Example | Notes |
|-----------|----------|---------|-------|
| `schedule` | Yes | `3a8b83c1-e195-40c3-8fb9-23af511d1a95` | Schedule ID from API 1 |
| `slot-type` | No | `NP` | Visit type code |
| `_count` | No | `5`, `10`, `20` | Max 20 slots per response |
| `start` | No | `2026-04-21T12:45:00Z` | For pagination — next page starts from this datetime |
| `practice_code` | No | `IFDECD` | Practice code |

**Success Response (200):**
```json
{
  "resourceType": "Bundle",
  "type": "searchset",
  "total": 5,
  "entry": [
    {
      "resource": {
        "resourceType": "Slot",
        "id": "a27136da-f475-4325-8559-dcbf98639174",
        "type": {
          "coding": [{
            "system": "Internal",
            "code": "NP",
            "display": "New Patient"
          }]
        },
        "schedule": { "reference": "3a8b83c1-e195-40c3-8fb9-23af511d1a95" },
        "freeBusyType": "free",
        "start": "2026-04-21T10:00:00.000-05:00",
        "end": "2026-04-21T11:00:00.000-05:00"
      }
    }
  ]
}
```

> **Pagination:** Pass the last slot's `start` datetime as the `start` parameter to get the next page.
> Save the `Slot.id` — you need it for Appointment Booking (API 3).

---

### API 3: Book Appointment (POST)

Books an appointment in a selected slot.

**Inbound:**
```
POST /ecw/scheduling/fhir/Appointment
Content-Type: application/fhir+json
```

**Outbound:**
```
POST https://azuhealow-preprod.healow.com/apps/fhir/Appointment?practice_code=IFDECD
```

> **Note:** The proxy URL handles internal routing to the correct `/dstu2/` or `/fhir/` path.

**Request Body:**
```json
{
  "resourceType": "Appointment",
  "contained": [
    {
      "resourceType": "Patient",
      "id": "patA",
      "name": [{
        "use": "usual",
        "family": ["Smith"],
        "given": ["John"],
        "suffix": ["MSc"]
      }],
      "telecom": [
        { "system": "phone", "value": "3459876543", "use": "mobile" },
        { "system": "email", "value": "john.smith@example.com", "use": "home" }
      ],
      "gender": "male",
      "birthDate": "1985-06-15",
      "address": [{
        "use": "home",
        "type": "both",
        "line": ["132", "My Street"],
        "city": "Kingston",
        "state": "NY",
        "postalCode": "12401",
        "country": "US"
      }],
      "communication": [{
        "language": {
          "coding": [{ "system": "urn:ietf:bcp:47", "code": "en", "display": "English" }]
        },
        "preferred": true
      }],
      "extension": [
        {
          "url": "http://hl7.org/fhir/us/core/StructureDefinition/us-core-race",
          "extension": [
            { "url": "ombCategory", "valueCoding": { "system": "urn:oid:2.16.840.1.113883.6.238", "code": "2106-3", "display": "White" } },
            { "url": "text", "valueString": "White" }
          ]
        },
        {
          "url": "http://hl7.org/fhir/us/core/StructureDefinition/us-core-ethnicity",
          "extension": [
            { "url": "ombCategory", "valueCoding": { "system": "urn:oid:2.16.840.1.113883.6.238", "code": "2186-5", "display": "Not Hispanic or Latino" } },
            { "url": "text", "valueString": "Not Hispanic or Latino" }
          ]
        }
      ]
    },
    {
      "resourceType": "Coverage",
      "type": {
        "coding": [{
          "system": "eCW_insurance_coding_system(Cash/Insurance/Not-Applicable)",
          "code": "insurance_code",
          "display": "insurance name"
        }],
        "text": "insurance name"
      }
    }
  ],
  "id": "",
  "status": "proposed",
  "reason": { "text": "Regular checkup" },
  "description": "Annual physical examination",
  "slot": [{ "reference": "a27136da-f475-4325-8559-dcbf98639174" }],
  "comment": "Patient prefers morning appointments",
  "participant": [
    { "actor": { "reference": "Practitioner/2002001597" }, "required": "required" },
    { "actor": { "reference": "#patA" }, "required": "required" }
  ]
}
```

**Patient Matching (CRITICAL):**

eCW uses these **4 fields** to match against existing patients:
1. First Name (`name.given`)
2. Last Name (`name.family`)
3. Date of Birth (`birthDate`)
4. Phone Number (`telecom.phone`)

| Match Result | Behavior |
|-------------|----------|
| All 4 match | Appointment booked directly on schedule |
| Any mismatch | Treated as new patient; provider settings determine if reserved or booked directly |

**Success Response v1 (200):**
```json
{
  "resourceType": "OperationOutcome",
  "text": {
    "div": "Your appointment has been reserved for 2026-04-21 12:00:00. Reference ID is 3bd3a5ee-43be-4cc3-9cf0-ae81cc16b564. Appt Block Id is 0. Appt Encounter Id is 30435."
  }
}
```

> - **Block ID = 0** → appointment booked directly on schedule
> - **Block ID != 0** → reserved as green block for front office review
> - **Reference ID** → use for cancellation (API 4) and tele-visit retrieval (API 5)

**Error — Slot Already Taken:**
```json
{
  "resourceType": "OperationOutcome",
  "text": {
    "div": "The time slot you selected is already taken. Sorry for the inconvenience. Next availabilities : DateTime-1 : 2026-04-21 13:00:00 DateTime-2 : 2026-04-21 13:15:00 DateTime-3 : 2026-04-21 13:30:00"
  }
}
```

---

### API 4: Cancel Appointment (PATCH → via PUT)

Cancels an existing appointment.

**Inbound (send as PUT since FHIR Listener doesn't support PATCH natively):**
```
PUT /ecw/scheduling/fhir/Appointment/{appointmentId}
Content-Type: application/fhir+json
```

**Body (JSON Patch format):**
```json
[{
  "op": "replace",
  "path": "/status",
  "value": "cancelled"
}]
```

> The channel source transformer detects the JSON Patch body and converts this to an actual HTTP PATCH when calling healow.

**Outbound (OIE → healow):**
```
PATCH https://azuhealow-preprod.healow.com/apps/fhir/Appointment/{appointmentId}?practice_code=IFDECD
Content-Type: application/json-patch+json
```

The `appointmentId` is the **Reference ID** from the booking response (API 3).

**Success Response (200):**
```json
{
  "resourceType": "OperationOutcome",
  "text": {
    "div": "Appointment cancelled successfully."
  }
}
```

---

### API 5: Update Appointment (PATCH → via PUT)

Updates an existing appointment's details (reschedule, change provider, etc.).

> **Note:** This API is available on the healow playground but not documented in the PDF docs. The FAQ states "eCW does not support the ability to cancel and reschedule appointments" — but the playground shows it works. Test carefully in pre-prod before relying on it.

**Inbound (send as PUT since FHIR Listener doesn't support PATCH natively):**
```
PUT /ecw/scheduling/fhir/Appointment/{appointmentId}
Content-Type: application/fhir+json
```

**Body (JSON Patch format — include only the fields you want to update):**
```json
[
  {"op": "replace", "path": "/slot/0/reference", "value": "{newSlotId}"},
  {"op": "replace", "path": "/participant/0/actor/reference", "value": "Practitioner/{newNPI}"},
  {"op": "replace", "path": "/start", "value": "2026-04-25T10:00:00-05:00"},
  {"op": "replace", "path": "/end", "value": "2026-04-25T11:00:00-05:00"}
]
```

> The channel source transformer detects the JSON Patch body and converts this to an actual HTTP PATCH when calling healow (same mechanism as Cancel).

**Outbound (OIE → healow):**
```
PATCH https://azuhealow-preprod.healow.com/apps/fhir/Appointment/{appointmentId}?practice_code=IFDECD
Content-Type: application/json-patch+json
```

**Updatable Fields (from healow playground):**

| Field | JSON Patch Path | Example Value | Notes |
|-------|----------------|---------------|-------|
| Slot Reference | `/slot/0/reference` | `{newSlotId}` | Move to a different time slot |
| Provider | `/participant/0/actor/reference` | `Practitioner/2002001597` | Change practitioner (by NPI) |
| Facility | `/participant/1/actor/reference` | `Location/3` | Change facility/location |
| Visit Code | `/type/coding/0/code` | `NP` | Change visit type |
| Visit Status | `/status` | `booked`, `pending` | Change appointment status |
| Date and Time | `/start` and `/end` | `2026-04-25T10:00:00-05:00` | Reschedule date/time |

**Example — Reschedule to a different slot:**
```json
[
  {"op": "replace", "path": "/slot/0/reference", "value": "bdeb3f0f-8f5f-4e45-8478-e60c3dc10591"}
]
```

**Example — Change provider:**
```json
[
  {"op": "replace", "path": "/participant/0/actor/reference", "value": "Practitioner/1234567890"}
]
```

**Example — Change visit type:**
```json
[
  {"op": "replace", "path": "/type/coding/0/code", "value": "FU"}
]
```

The `appointmentId` is the **Reference ID** from the booking response (API 3).

---

### API 6: Retrieve Tele-visit Link (GET)

Gets the video visit link for a virtual appointment.

**Inbound:**
```
GET /ecw/scheduling/fhir/Appointment?_id={appointmentId}&type=VR
```

**Outbound:**
```
GET https://azuhealow-preprod.healow.com/apps/fhir/Appointment?_id={appointmentId}&type=VR&practice_code=IFDECD
```

**Success Response (200):**
```json
{
  "resourceType": "Bundle",
  "type": "searchset",
  "total": 1,
  "entry": [{
    "resource": {
      "resourceType": "Appointment",
      "id": "kfqHBSUlGsAfrOeAPFALUwKDiPeYaU-H4LC7qZXAoI4",
      "extension": [{
        "url": "http://hl7.org.au/fhir/StructureDefinition/telehealth-videolink",
        "valueUri": "http://healow-preprod.healow.com/apps/tv/custom/1WY-0LH-PZQ-QPOD"
      }],
      "type": {
        "coding": [{
          "system": "http://terminology.hl7.org/CodeSystem/v3-ActCode",
          "code": "VR",
          "display": "virtual"
        }]
      }
    }
  }]
}
```

> The tele-visit link is in `entry[0].resource.extension[0].valueUri`.

---

## Error Codes (all APIs)

| HTTP Code | Description | Example |
|-----------|-------------|---------|
| 400 | Bad Request | Invalid params, rate limit hit (100/60s), locked appointment |
| 401 | Unauthorized | Missing/invalid Bearer token, missing "Bearer" prefix |
| 403 | Forbidden | Valid token but wrong scope |
| 408 | Request Timeout | Service timed out |
| 500 | Internal Server Error | Server issue, deleted appointment, not in pending status |

**Auth Error Response:**
```json
{
  "error": {
    "message": "An access token is required to request this resource.",
    "type": "OAuthException",
    "reason": "unauthorized"
  }
}
```

---

## Deployment

### Prerequisites

1. Ensure `fhir_channel_api_key` = `pmp-fhir-xK9mNqR7sLwJ4hYcB3n` exists in configurationMap (shared with other channels)
2. Ensure port `7070` is mapped in docker-compose

> The healow Bearer token and base URL are hardcoded in the channel XML — no additional configurationMap entries needed.

### Deploy Sequence (standard OIE flow)

```bash
# 1. Login
curl -sk -c /tmp/oie_cookies.txt -X POST \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d "username=admin&password=admin" \
  "https://localhost:8443/api/users/_login"

# 2. Delete existing channel (if any)
curl -sk -b /tmp/oie_cookies.txt -X DELETE \
  -H "X-Requested-With: XMLHttpRequest" \
  "https://localhost:8443/api/channels/ecw-scheduling-fhir-v1"

# 3. Restart oie_db (clears DB cache — CRITICAL)
docker restart oie_db

# 4. Wait for DB to be ready
sleep 10

# 5. Import channel
curl -sk -b /tmp/oie_cookies.txt -X PUT \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  --data-binary @ECW_Scheduling_FHIR.xml \
  "https://localhost:8443/api/channels/ecw-scheduling-fhir-v1"

# 6. Deploy channel
curl -sk -b /tmp/oie_cookies.txt -X POST \
  -H "Content-Type: application/json" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d '{"channelIds":["ecw-scheduling-fhir-v1"],"returnErrors":true}' \
  "https://localhost:8443/api/channels/_deploy"

# 7. Restart oie container
docker restart oie

# 8. Wait and verify
sleep 15
```

### For Live Server (195.26.240.104)

Use the live server operations guide. Replace `localhost:8443` with `195.26.240.104:8443` and use `PUT` for import (not POST). No docker access from local — ask if oie_db restart is needed.

---

## Test Commands

### 1. Schedule Search
```bash
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  'http://localhost:7070/ecw/scheduling/fhir/Schedule?actor=2002001597&actor.location=3&date=ge2026-04-21&type=none&identifier=none&practice_code=IFDECD' \
  | python3 -m json.tool
```

### 2. Slot Search (use schedule ID from step 1)
```bash
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  'http://localhost:7070/ecw/scheduling/fhir/Slot?schedule={scheduleId}&slot-type=NP&_count=5&practice_code=IFDECD' \
  | python3 -m json.tool
```

### 3. Book Appointment (use slot ID from step 2)
```bash
curl -s -X POST \
  -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  -H "Content-Type: application/fhir+json" \
  'http://localhost:7070/ecw/scheduling/fhir/Appointment' \
  -d '{
    "resourceType": "Appointment",
    "contained": [{
      "resourceType": "Patient",
      "id": "patA",
      "name": [{"family": ["Test"], "given": ["Patient"]}],
      "telecom": [
        {"system": "phone", "value": "0000000000", "use": "mobile"},
        {"system": "email", "value": "test@test.com", "use": "home"}
      ],
      "gender": "male",
      "birthDate": "1990-01-01"
    }],
    "status": "proposed",
    "slot": [{"reference": "{slotId}"}],
    "participant": [
      {"actor": {"reference": "Practitioner/2002001597"}, "required": "required"},
      {"actor": {"reference": "#patA"}, "required": "required"}
    ]
  }' | python3 -m json.tool
```

> **For production testing:** Use `"Test"` as patient last name.

### 4. Cancel Appointment (use Reference ID from step 3)
```bash
curl -s -X PUT \
  -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  -H "Content-Type: application/fhir+json" \
  'http://localhost:7070/ecw/scheduling/fhir/Appointment/{appointmentId}' \
  -d '[{"op":"replace","path":"/status","value":"cancelled"}]' \
  | python3 -m json.tool
```

> Note: Send as **PUT** (not PATCH). The channel converts it to PATCH when calling healow.

### 5. Update Appointment (use Reference ID from step 3)
```bash
# Reschedule to a different slot
curl -s -X PUT \
  -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  -H "Content-Type: application/fhir+json" \
  'http://localhost:7070/ecw/scheduling/fhir/Appointment/{appointmentId}' \
  -d '[{"op":"replace","path":"/slot/0/reference","value":"{newSlotId}"}]' \
  | python3 -m json.tool
```

```bash
# Change provider + reschedule
curl -s -X PUT \
  -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  -H "Content-Type: application/fhir+json" \
  'http://localhost:7070/ecw/scheduling/fhir/Appointment/{appointmentId}' \
  -d '[{"op":"replace","path":"/participant/0/actor/reference","value":"Practitioner/2002001597"},{"op":"replace","path":"/slot/0/reference","value":"{newSlotId}"}]' \
  | python3 -m json.tool
```

> Note: Send as **PUT** (not PATCH). Same mechanism as Cancel — the channel detects JSON Patch body and converts to PATCH.

### 6. Tele-visit Link (use Reference ID from step 3)
```bash
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  'http://localhost:7070/ecw/scheduling/fhir/Appointment?_id={appointmentId}&type=VR' \
  | python3 -m json.tool
```

### 7. Error Case — Missing API Key
```bash
curl -s 'http://localhost:7070/ecw/scheduling/fhir/Schedule' | python3 -m json.tool
```

Expected: `{"resourceType":"OperationOutcome","issue":[{"severity":"error","code":"security","diagnostics":"Invalid or missing API key"}]}`

---

## Important Notes

1. **Date format**: Always use `ge` (>=) or `gt` (>) prefix before date: `ge2026-04-21`
2. **Slot pagination**: Pass the `start` parameter with the last slot's datetime to get the next page
3. **Patient matching**: eCW matches on first name + last name + DOB + phone. All 4 must match for direct booking; any mismatch = new patient
4. **Booking models**: Direct Booking (Block ID=0, auto-placed on schedule) vs Reservation/Block (Block ID!=0, green block for front office review)
5. **Production testing**: Use `"Test"` as patient last name
6. **No appointment query**: eCW does NOT support searching for a specific patient's appointments — store booking confirmations locally in Echelon
7. **Token is static**: No programmatic refresh — if expired, get a new one from the healow dashboard and update configurationMap
8. **Rate limit**: 100 calls per 60 seconds — implement client-side throttling in Echelon
9. **v2 booking endpoint**: For extended response (includes Encounter/Patient locations), POST to `/v2/Appointment` instead of `/Appointment`. This maps to healow's `/dstu2/v2/Appointment` endpoint
