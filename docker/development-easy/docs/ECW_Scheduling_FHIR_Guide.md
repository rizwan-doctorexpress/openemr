# ECW Scheduling FHIR Channel — Complete Guide

## Overview

The **ECW_Scheduling_FHIR** channel is a Mirth Connect OIE channel that proxies scheduling requests from Echelon to the **healow FHIR Scheduling API** (eClinicalWorks pre-production environment). It supports searching schedules/slots, booking appointments, cancelling appointments, updating/rescheduling appointments, and retrieving tele-visit links.

**Channel file:** `ECW_Scheduling_FHIR.xml`

---

## Credentials & Environment

| Key | Value |
|-----|-------|
| **App Name** | DoctorsExpress Echelon Scheduling |
| **Practice Code** | `IFDECD` |
| **NPI** | `2002001593` |
| **Location ID** | `3` |
| **Proxy Base URL** | `https://azuhealow-preprod.healow.com/apps/fhir` |
| **Practice Code Param** | `practice_code=IFDECD` (query parameter on GET requests) |
| **API Version Param (v2)** | `api_version=2` (query parameter on POST Appointment for v2 booking, PATCH cancel) |
| **Operation Param (v3)** | `operation=2` (query parameter on PATCH Appointment for v3 update/reschedule) |
| **Scheduling Token** | `AA1.W4QVB2DN3QsEwi03tTVtYLYxUtmWQY2SC1y2wAhGMlRbT2NuQsuchh4dsFmjhIgaR2M6Y3aUE0vTBN7XtPXrUA6OCYyOSzobDvCaU05G2vjy6N21tfucwmVXR9JrC-LlFM3A9K7gKUvWjwzodHPqG1_T34Cnzj65Kr3LvF6b_BJWbxnD3nE9S09ww1LRPrq4` |
| **Auth Method** | Static Bearer token (no OAuth/JWT refresh needed) |
| **Rate Limit** | 100 calls per 60 seconds |
| **Max Slots Per Response** | 20 |
| **Schedule Search Horizon** | 180 days from entered date |
| **eCW Case Number** | #13438067 |

> **Token is static** — no programmatic refresh. If expired, get a new one from the healow dashboard.

---

## healow API v1 vs v2

healow has three API versions accessible via the same proxy URL:

| Version | Triggered By | Purpose | Notes |
|---------|-------------|---------|-------|
| **v1** (default) | No special param | GET Schedule/Slot/Appointment | Reference ID from v1 does NOT work for cancel |
| **v2** | `?api_version=2` | POST booking, PATCH cancel | Returns Encounter UUID required for cancel/update |
| **v3** | `?operation=2` | PATCH update/reschedule | Slot, date/time, visit status, provider, facility |

**The channel routes automatically:**
- GET requests → v1 (no version param)
- POST booking → v2 (`?api_version=2`)
- PATCH cancel (body contains `"cancelled"`) → v2 (`?api_version=2&practice_code=IFDECD`)
- PATCH update (any other body) → v3 (`?practice_code=IFDECD&operation=2`)

### How v2/v3 were discovered

The "direct URLs" are just 307 redirects to the proxy URL with query parameters:

| Direct URL | Redirects To |
|-----------|-------------|
| `/apps/api/v1/fhir/IFDECD/dstu2/v2/Appointment` | `/apps/fhir/Appointment?api_version=2` |
| `/apps/api/v1/fhir/IFDECD/dstu2/v3/Appointment/{id}` | `/apps/fhir/Appointment/{id}?practice_code=IFDECD&operation=2` |

So v2/v3 are not separate endpoints — they're the same proxy URL with different query parameters. The channel uses the final URLs directly to avoid redirect issues (FHIR Sender and Apache HttpClient don't follow POST/PATCH redirects by default).

### v2 Booking Response

```json
{
  "resourceType": "Bundle",
  "id": "a4438db6-fc03-4eb3-a7a6-8079f41da645",
  "type": "transaction-response",
  "entry": [
    {
      "resource": {
        "resourceType": "OperationOutcome",
        "text": {
          "div": "Your appointment has been reserved for 2026-05-05 15:00:00. Reference ID is fd9e34e6-825f-404e-b3f4-0b48667c469e. Appt Block Id is 0. Appt Encounter Id is 46590."
        }
      }
    },
    {
      "response": {
        "status": "1",
        "location": "Encounter/3CEFP.m3wNowvbXnIJ5rpPfOcF3rFstQtCNLl31oWTMjOh2cXL7T9cF79tuDOmn-"
      }
    },
    {
      "response": {
        "status": "1",
        "location": "Patient/3CEFP.m3wNowvbXnIJ5rpBcP33VKAIooP1exv63eDzE"
      }
    }
  ]
}
```

Key fields:
- **Reference ID** (in `entry[0].resource.text.div`): `fd9e34e6-...` — v1 style UUID, does NOT work for cancel
- **Encounter UUID** (in `entry[1].response.location`): `3CEFP.m3wNow...` — **required for cancel**
- **Patient reference** (in `entry[2].response.location`): encoded patient ID

### Content-Type for v2

| Operation | Content-Type |
|-----------|-------------|
| POST Appointment (booking) | `application/json+fhir` (DSTU2 type) |
| PATCH Appointment (cancel) | `application/json-patch+json` (RFC 6902) |
| PATCH Appointment (update) | `application/json-patch+json` (RFC 6902) |

> `application/fhir+json` and `application/json` both return 415 on v2. Must use `application/json+fhir` for POST.

---

## Channel Architecture

```
ECW_Scheduling_FHIR (FHIR Listener, port 7070)
|
+-- Source Filter: validateHttpApiKey() [reuses existing fhir_channel_api_key]
+-- Source Transformer:
|     - Extract requestMethod, requestURI, queryString from sourceMap
|     - Build healow target URL: baseUrl + resourcePath
|     - For POST Appointment: append ?api_version=2 (v2 booking)
|     - Set Bearer auth from hardcoded token
|     - If PUT with JSON Patch body:
|       - Cancel (path=/status, value=cancelled) → PATCH with ?api_version=2&practice_code (v2)
|       - Update (any other patch) → PATCH with ?practice_code&operation=2 (v3)
|
+-- d1 "healow GET"   Filter(method==GET)  --> FHIR Sender GET  --> healow (v1)
+-- d2 "healow POST"  Filter(method==POST) --> FHIR Sender POST --> healow (v2 via ?api_version=2)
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
- PATCH (cancel and update) is handled via scripted Apache HttpClient with `LaxRedirectStrategy` in the source transformer since FHIR Sender doesn't support PATCH as a method
- Client sends **PUT** with JSON Patch body; source transformer detects it and routes to the correct version:
  - Cancel (`"value": "cancelled"`) → v2 with `?api_version=2&practice_code=IFDECD`
  - Update (any other patch) → v3 with `?practice_code=IFDECD&operation=2`

### Channel Properties

| Property | Value |
|----------|-------|
| Channel ID | `ecw-scheduling-fhir-v1` |
| Channel Name | `ECW_Scheduling_FHIR` |
| Port | `7070` |
| Context Path | `/ecw/scheduling/fhir` |
| Response Variable | `Postprocessor` |
| Response Content-Type | `application/fhir+json` |
| d2 POST Content-Type | `application/json+fhir` (DSTU2, required by v2) |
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

All requests go through the same healow proxy base URL. The `api_version=2` param triggers v2 behavior for Appointment writes:

| Inbound Request | healow Target URL | Notes |
|----------------|-------------------|-------|
| `GET /Schedule?...` | `/apps/fhir/Schedule?...&practice_code=IFDECD` | v1, via d1 FHIR Sender |
| `GET /Slot?...` | `/apps/fhir/Slot?...&practice_code=IFDECD` | v1, via d1 FHIR Sender |
| `POST /Appointment` | `/apps/fhir/Appointment?api_version=2` | v2, via d2 FHIR Sender |
| `PUT /Appointment/{id}` (cancel body) | `PATCH /apps/fhir/Appointment/{id}?api_version=2&practice_code=IFDECD` | v2, via scripted HttpClient |
| `PUT /Appointment/{id}` (update body) | `PATCH /apps/fhir/Appointment/{id}?practice_code=IFDECD&operation=2` | v3, via scripted HttpClient |
| `GET /Appointment?...` | `/apps/fhir/Appointment?...&practice_code=IFDECD` | v1, via d1 FHIR Sender |

> **Note:** `practice_code=IFDECD` is auto-injected by the channel for GET requests (via `searchParams`). For POST, it's not needed. For PATCH (cancel/update), it's added explicitly in the scripted HttpClient.
> **Cancel vs Update detection:** If the JSON Patch body contains `"path": "/status"` with `"value": "cancelled"`, it's routed as cancel (v2). Any other patch body is routed as update (v3).

---

## healow API Reference

### Common Headers (sent to healow on all requests)

```
Authorization: Bearer {scheduling_token}
Accept: */*
```

> Content-Type varies by operation — see individual APIs below.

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
| `actor` | Yes | `2002001593` | Provider NPI |
| `actor.location` | Yes | `3` | Facility/Location ID |
| `date` | Yes | `ge2026-04-21` | `ge` = greater/equal, `gt` = greater than. Searches 180 days forward |
| `type` | No | `NP`, `none` | Visit type code mapped in EMR. Use `none` if no rules |
| `identifier` | No | `none` | Always `none` |
| `practice_code` | No | `IFDECD` | Auto-injected by channel if missing |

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
      "actor": { "reference": "2002001593" },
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
| `practice_code` | No | `IFDECD` | Auto-injected by channel if missing |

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

### API 3: Book Appointment (POST) — v2

Books an appointment in a selected slot. Uses v2 (`?api_version=2`) to get the Encounter UUID required for cancellation.

**Inbound:**
```
POST /ecw/scheduling/fhir/Appointment
Content-Type: application/json+fhir
```

**Outbound (channel appends ?api_version=2 automatically):**
```
POST https://azuhealow-preprod.healow.com/apps/fhir/Appointment?api_version=2
Content-Type: application/json+fhir
```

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
    { "actor": { "reference": "Practitioner/2002001593" }, "required": "required" },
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

**Success Response — v2 (200):**
```json
{
  "resourceType": "Bundle",
  "id": "a4438db6-fc03-4eb3-a7a6-8079f41da645",
  "type": "transaction-response",
  "entry": [
    {
      "resource": {
        "resourceType": "OperationOutcome",
        "text": {
          "div": "Your appointment has been reserved for 2026-05-05 15:00:00. Reference ID is fd9e34e6-825f-404e-b3f4-0b48667c469e. Appt Block Id is 0. Appt Encounter Id is 46590."
        }
      }
    },
    {
      "response": {
        "status": "1",
        "location": "Encounter/3CEFP.m3wNowvbXnIJ5rpPfOcF3rFstQtCNLl31oWTMjOh2cXL7T9cF79tuDOmn-"
      }
    },
    {
      "response": {
        "status": "1",
        "location": "Patient/3CEFP.m3wNowvbXnIJ5rpBcP33VKAIooP1exv63eDzE"
      }
    }
  ]
}
```

**Key fields in v2 response:**

| Field | Location | Example | Usage |
|-------|----------|---------|-------|
| Reference ID | `entry[0].resource.text.div` (parsed) | `fd9e34e6-825f-404e-b3f4-0b48667c469e` | v1 style UUID — does NOT work for cancel |
| **Encounter UUID** | `entry[1].response.location` (after `Encounter/`) | `3CEFP.m3wNow...` | **Required for cancel** |
| Encounter ID | `entry[0].resource.text.div` (parsed) | `46590` | Internal eCW encounter number |
| Block ID | `entry[0].resource.text.div` (parsed) | `0` | 0=direct booking, non-0=reserved block |
| Patient reference | `entry[2].response.location` | `Patient/3CEFP.m3wNow...` | Encoded patient ID |

> **CRITICAL:** Save the **Encounter UUID** from `entry[1].response.location` — this is the only ID that works for cancellation. The Reference ID from the text div does NOT work.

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

### API 4: Cancel Appointment (PATCH → via PUT) — v2

Cancels an existing appointment using the Encounter UUID from the v2 booking response.

**Inbound (send as PUT since FHIR Listener doesn't support PATCH natively):**
```
PUT /ecw/scheduling/fhir/Appointment/{encounterUuid}
Content-Type: application/json-patch+json
```

**Body (JSON Patch format):**
```json
[{
  "op": "replace",
  "path": "/status",
  "value": "cancelled"
}]
```

> The channel source transformer detects the JSON Patch body (`"op"` + `"replace"`) and converts this to an actual HTTP PATCH when calling healow. Uses `LaxRedirectStrategy` to handle any 307 redirects.

**Outbound (OIE → healow):**
```
PATCH https://azuhealow-preprod.healow.com/apps/fhir/Appointment/{encounterUuid}?api_version=2&practice_code=IFDECD
Content-Type: application/json-patch+json
```

The `encounterUuid` is the **Encounter UUID** from `entry[1].response.location` in the v2 booking response — NOT the Reference ID.

**Success Response (200):**
```json
{
  "resourceType": "OperationOutcome",
  "text": {
    "div": "Your appointment reserved for 2026-05-05 15:00:00 has been cancelled."
  }
}
```

**Error — Invalid Appointment Id:**
```json
{
  "resourceType": "OperationOutcome",
  "text": {
    "div": "Invalid Appointment Id."
  }
}
```
> This error occurs when using the v1 Reference ID instead of the v2 Encounter UUID.

**Error — Invalid Practice Code:**
```json
{
  "resourceType": "OperationOutcome",
  "text": {
    "div": "Invalid Practice Code."
  }
}
```
> This error occurs when `practice_code=IFDECD` is missing from the PATCH URL.

---

### API 5: Update/Reschedule Appointment (PATCH → via PUT) — v3

Updates an existing appointment. Supports changing slot (reschedule), date/time, visit status, provider, and facility.

**Inbound (send as PUT since FHIR Listener doesn't support PATCH natively):**
```
PUT /ecw/scheduling/fhir/Appointment/{encounterUuid}
Content-Type: application/json-patch+json
```

**Outbound (OIE → healow, channel adds operation=2):**
```
PATCH https://azuhealow-preprod.healow.com/apps/fhir/Appointment/{encounterUuid}?practice_code=IFDECD&operation=2
Content-Type: application/json-patch+json
```

**Updatable Fields (from healow playground):**

| Field | JSON Patch Path | Value Format | Example |
|-------|----------------|--------------|---------|
| Slot (reschedule) | `/slot` | Slot ID string | `"34a620c5-b0f1-4c3f-abf4-2a605cea19af"` |
| Date and Time | `/start` | `yyyy-MM-ddTHH:mm:ssZ` | `"2026-05-10T14:00:00Z"` |
| Visit Status | `/status` | eCW visit status string | (provider-specific codes) |
| Provider | `/provider` | Provider reference | (TBD — ask healow for format) |
| Facility | `/facility` | Facility reference | (TBD — ask healow for format) |
| Visit Code | `/visitCode` | Visit type code | (TBD — ask healow for format) |

**Example — Reschedule to different slot:**
```json
[{
  "op": "replace",
  "path": "/slot",
  "value": "34a620c5-b0f1-4c3f-abf4-2a605cea19af"
}]
```

**Example — Change date/time:**
```json
[{
  "op": "replace",
  "path": "/start",
  "value": "2026-05-10T14:00:00Z"
}]
```

**Success Response (200):**
```json
{
  "resourceType": "OperationOutcome",
  "text": {
    "div": "The appointment has been updated."
  }
}
```

**Error — Invalid request:**
```json
{
  "resourceType": "OperationOutcome",
  "text": {
    "div": "Invalid request."
  }
}
```
> This error occurs when using the wrong URL (missing `operation=2`) or wrong patch format.

> **Note:** The `operation=2` parameter maps to healow v3 (`/dstu2/v3/`). The v3 direct URL redirects to the proxy URL with `?practice_code=IFDECD&operation=2`. The channel uses the final URL directly.

---

### API 6: Retrieve Tele-visit Link (GET)

Gets the video visit link for a virtual appointment.

**Inbound:**
```
GET /ecw/scheduling/fhir/Appointment?_id={encounterUuid}&type=VR
```

**Outbound:**
```
GET https://azuhealow-preprod.healow.com/apps/fhir/Appointment?_id={encounterUuid}&type=VR&practice_code=IFDECD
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

> The tele-visit link is in `entry[0].resource.extension[0].valueUri`. Only works for appointments booked as virtual visit type (VR). Not tested on pre-prod.

---

## Error Codes (all APIs)

| HTTP Code | Description | Example |
|-----------|-------------|---------|
| 400 | Bad Request | Invalid params, rate limit hit (100/60s), locked appointment |
| 401 | Unauthorized | Missing/invalid Bearer token, missing "Bearer" prefix |
| 403 | Forbidden | Valid token but wrong scope |
| 408 | Request Timeout | Service timed out |
| 415 | Unsupported Media Type | Wrong Content-Type (e.g., `application/fhir+json` instead of `application/json+fhir` on v2) |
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

# 6. Restart oie container (deploy often fails after oie_db restart; restart fixes it)
docker restart oie

# 7. Wait for auto-deploy (initialState=STARTED)
sleep 30
```

> **Note:** Deploy via API (`POST /_deploy`) often returns 500 after oie_db restart. Restarting the oie container is more reliable — the channel auto-deploys on startup.

### For Live Server (195.26.240.104)

Use the live server operations guide. Replace `localhost:8443` with `195.26.240.104:8443` and use `PUT` for import (not POST). No docker access from local — ask if oie_db restart is needed.

---

## Test Commands

### 1. Schedule Search
```bash
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  'http://localhost:7070/ecw/scheduling/fhir/Schedule?actor=2002001593&actor.location=3&date=ge2026-05-05&type=none&identifier=none&practice_code=IFDECD' \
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
  -H "Content-Type: application/json+fhir" \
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
      {"actor": {"reference": "Practitioner/2002001593"}, "required": "required"},
      {"actor": {"reference": "#patA"}, "required": "required"}
    ]
  }' | python3 -m json.tool
```

> **Content-Type must be `application/json+fhir`** (not `application/fhir+json`).
> Save the **Encounter UUID** from `entry[1].response.location` for cancel.

### 4. Cancel Appointment (use Encounter UUID from step 3)
```bash
curl -s -X PUT \
  -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  -H "Content-Type: application/json-patch+json" \
  'http://localhost:7070/ecw/scheduling/fhir/Appointment/{encounterUuid}' \
  -d '[{"op":"replace","path":"/status","value":"cancelled"}]' \
  | python3 -m json.tool
```

> Send as **PUT** (not PATCH). The channel converts it to PATCH when calling healow.
> Use the **Encounter UUID** (e.g., `3CEFP.m3wNow...`), NOT the Reference ID.

### 5. Update Appointment — Reschedule Slot (use Encounter UUID from step 3)
```bash
curl -s -X PUT \
  -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  -H "Content-Type: application/json-patch+json" \
  'http://localhost:7070/ecw/scheduling/fhir/Appointment/{encounterUuid}' \
  -d '[{"op":"replace","path":"/slot","value":"{newSlotId}"}]' \
  | python3 -m json.tool
```

> Send as **PUT** (not PATCH). The channel detects a non-cancel patch and routes to v3 (`operation=2`).
> Use the **Encounter UUID** from step 3.

### 5b. Update Appointment — Change Date/Time
```bash
curl -s -X PUT \
  -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  -H "Content-Type: application/json-patch+json" \
  'http://localhost:7070/ecw/scheduling/fhir/Appointment/{encounterUuid}' \
  -d '[{"op":"replace","path":"/start","value":"2026-05-10T14:00:00Z"}]' \
  | python3 -m json.tool
```

### 6. Tele-visit Link (use Encounter UUID from step 3)
```bash
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  'http://localhost:7070/ecw/scheduling/fhir/Appointment?_id={encounterUuid}&type=VR' \
  | python3 -m json.tool
```

### 7. Error Case — Missing API Key
```bash
curl -s 'http://localhost:7070/ecw/scheduling/fhir/Schedule' | python3 -m json.tool
```

Expected: `{"resourceType":"OperationOutcome","issue":[{"severity":"error","code":"security","diagnostics":"Invalid or missing API key"}]}`

---

## Postman Collection

A Postman collection is available at: `ECW_Scheduling_FHIR_Postman.json`

It includes two folders:
- **Via OIE (port 7070)** — requests through the channel with X-API-Key auth
- **Direct to healow** — requests directly to healow with Bearer token (bypassing OIE)

Test scripts auto-extract `schedule_id`, `slot_id`, and `encounter_uuid` from responses.

---

## Important Notes

1. **v2 for booking/cancel, v3 for update**: The channel uses `?api_version=2` for booking (POST) and cancel (PATCH), and `?operation=2` for update (PATCH). Cancel and update are differentiated by the JSON Patch body content
2. **Content-Type matters**: POST booking must use `application/json+fhir` (DSTU2 type). Cancel and update must use `application/json-patch+json`. Using `application/fhir+json` returns 415 on v2
3. **307 redirect**: Both v2 (`/dstu2/v2/`) and v3 (`/dstu2/v3/`) direct URLs redirect to the proxy URL with query params. The channel uses the final URLs directly to avoid redirect issues
4. **Date format**: Always use `ge` (>=) or `gt` (>) prefix before date: `ge2026-04-21`
5. **Slot pagination**: Pass the `start` parameter with the last slot's datetime to get the next page
6. **Patient matching**: eCW matches on first name + last name + DOB + phone. All 4 must match for direct booking; any mismatch = new patient
7. **Booking models**: Direct Booking (Block ID=0, auto-placed on schedule) vs Reservation/Block (Block ID!=0, green block for front office review)
8. **Production testing**: Use `"Test"` as patient last name
9. **No appointment query**: eCW does NOT support searching for a specific patient's appointments — store booking confirmations locally in Echelon
10. **Token is static**: No programmatic refresh — if expired, get a new one from the healow dashboard and update the channel XML
11. **Rate limit**: 100 calls per 60 seconds — implement client-side throttling in Echelon
12. **Update/reschedule supported via v3**: Use `?operation=2` (v3) with JSON Patch to update slot, date/time, visit status, provider, or facility. The channel auto-detects cancel vs update from the patch body
