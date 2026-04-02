# FHIR Patient & Practitioner Resource Extension -- Implementation Document

**Date:** April 1, 2026
**Channel File:** `DEV_FHIR_Appointment_CRUD.xml` (renamed internally to `DEV_FHIR_Resource_CRUD`)
**Channel Location:** `/healthcare_setup/oie/channels/DEV_FHIR_Appointment_CRUD.xml`
**Branch:** `FHIR-CRUD-Implementation-patient-practitioner-echelon-254`
**Environment:** Local development (Docker-based OpenEMR + OIE)

---

## Table of Contents

1. [Executive Summary](#1-executive-summary)
2. [Background and Motivation](#2-background-and-motivation)
3. [Architecture Overview](#3-architecture-overview)
4. [Detailed Changes](#4-detailed-changes)
   - 4.1 [FHIR Listener Resource Map](#41-fhir-listener-resource-map)
   - 4.2 [OAuth Scope Updates](#42-oauth-scope-updates)
   - 4.3 [OpenEMR Database: OAuth Client Scope](#43-openemr-database-oauth-client-scope)
   - 4.4 [Channel Metadata Rename](#44-channel-metadata-rename)
   - 4.5 [Empty Search Result Messaging](#45-empty-search-result-messaging)
   - 4.6 [Query Parameter Forwarding](#46-query-parameter-forwarding)
5. [API Reference](#5-api-reference)
6. [Request and Response Examples](#6-request-and-response-examples)
7. [Files Changed](#7-files-changed)
8. [Known Issues and Open Items](#8-known-issues-and-open-items)
9. [Production Deployment Plan](#9-production-deployment-plan)
10. [Appendix: Full Source Transformer Code](#10-appendix-full-source-transformer-code)

---

## 1. Executive Summary

The existing OIE (Open Integration Engine) FHIR channel -- originally built to proxy only Appointment CRUD operations -- was extended to additionally support **Patient** and **Practitioner** FHIR resources. All three resources are now served through a single channel on port **7069**, with OAuth token acquisition handled internally so that external callers do not need to supply authentication headers.

**Key outcome:** A single unified endpoint at `http://{oie_host}:7069/fhir/...` now supports:

| Resource | Create | Read | Update | Delete |
|---|:---:|:---:|:---:|:---:|
| Appointment | Yes | Yes | Yes | Yes |
| Patient | Yes | Yes | Yes | No |
| Practitioner | Yes | Yes | Yes | No* |

\* Practitioner DELETE is configured in the channel but OpenEMR's FHIR API does not support it.

**No new files were created in OpenEMR. No OpenEMR PHP code was modified.** OpenEMR already supports all required FHIR operations natively; the work was entirely within the OIE channel configuration and the OpenEMR OAuth client database record.

---

## 2. Background and Motivation

### Prior State

- A single OIE channel (`DEV_FHIR_Appointment_CRUD`) existed to proxy FHIR Appointment requests to the local development OpenEMR instance.
- The channel listened on port 7069 with a context path of `/fhir`.
- It contained four destination connectors, each filtered by HTTP method (GET, POST, PUT, DELETE), all pointing to `http://host.docker.internal:8300/apis/default/fhir${destinationPath}`.
- The source transformer was already resource-agnostic: it extracted the URI path and built `${destinationPath}` dynamically, meaning it would forward any FHIR resource path -- but the FHIR Listener's `resourceMap` only declared `Appointment`, so requests for other resources were rejected at the listener level.
- OAuth token acquisition was performed inline in the source transformer using the password grant flow.

### Business Requirement

The integration layer needed to support **patient demographic lookups** (search by name, date of birth, email) and **practitioner management** through the same OIE proxy, maintaining the same auth-free interface pattern already established for Appointments.

### Design Decision

Rather than creating separate channels for Patient and Practitioner (which would require additional ports and duplicate OAuth logic), the existing channel was extended by:

1. Adding new resource entries to the FHIR Listener's `resourceMap`.
2. Expanding the OAuth scope to cover the new resources.
3. Updating the OAuth client registration in OpenEMR's database.

This approach leverages the channel's inherently resource-agnostic architecture and avoids code duplication.

---

## 3. Architecture Overview

```
External Caller (no auth needed)
        |
        v
+-------------------------------+
| OIE - FHIR Resource Listener |   Port 7069
| Context Path: /fhir           |   FHIR R4, JSON only
+-------------------------------+
| resourceMap:                  |
|   - Appointment (CRUD)        |
|   - Patient     (CRU)        |
|   - Practitioner (CRU)       |
+-------------------------------+
        |
        v
+-------------------------------+
| Source Transformer            |
| 1. Extract URI path           |
| 2. Build destinationPath      |
| 3. Forward query parameters   |
| 4. OAuth2 password grant      |
|    -> authHeader              |
+-------------------------------+
        |
        v  (filtered by httpMethod)
+-------+--------+--------+---------+
|  d1   |   d2   |   d3   |   d4    |
|  GET  |  POST  |  PUT   | DELETE  |
+-------+--------+--------+---------+
        |
        v
+-------------------------------+
| OpenEMR FHIR API              |
| http://host.docker.internal   |
|   :8300/apis/default/fhir/... |
+-------------------------------+
        |
        v
+-------------------------------+
| Postprocessor                 |
| 1. Route active destination   |
|    response -> d1 (source     |
|    response variable)         |
| 2. Detect empty Bundle and    |
|    inject "no results" msg    |
+-------------------------------+
        |
        v
External Caller receives response
```

### Key Design Properties

- **Response variable:** `d1` -- the source connector is configured to return `d1`'s response. For non-GET requests, the postprocessor copies the active destination's response into `d1`.
- **Data types:** FHIR R4 inbound and outbound, JSON serialization throughout.
- **OAuth flow:** Password grant executed per-request in the source transformer. The token is stored in `channelMap` as `authHeader` and injected into every destination connector's `Authorization` header.
- **Timeout:** 30 seconds on both the FHIR Listener and all destination connectors.

---

## 4. Detailed Changes

### 4.1 FHIR Listener Resource Map

The FHIR Listener's `resourceMap` was extended from one entry to three.

#### Interaction Matrix

| Interaction | Appointment | Patient | Practitioner |
|---|:---:|:---:|:---:|
| `FHIR_READ` | Yes | Yes | Yes |
| `FHIR_VREAD` | Yes | Yes | Yes |
| `FHIR_SEARCH_TYPE` | Yes | Yes | Yes |
| `FHIR_CREATE` | Yes | Yes | Yes |
| `FHIR_UPDATE` | Yes | Yes | Yes |
| `FHIR_DELETE` | Yes | **No** | Yes* |

\* Practitioner DELETE is configured but OpenEMR does not actually support it.

**Rationale for no Patient DELETE:** Patient records should not be deletable through the integration layer. This is a deliberate safety constraint.

---

### 4.2 OAuth Scope Updates

The OAuth scope string in the source transformer was expanded:

```
openid api:fhir api:oemr user/Appointment.read user/Appointment.write user/Patient.read user/Patient.write user/Practitioner.read user/Practitioner.write site:default
```

---

### 4.3 OpenEMR Database: OAuth Client Scope

The OAuth client registered in OpenEMR's `oauth_clients` table must have its `scope` column updated:

```sql
UPDATE oauth_clients
SET scope = 'openid offline_access api:oemr api:fhir
             user/Appointment.read user/Appointment.write
             user/Patient.read user/Patient.write
             user/Practitioner.read user/Practitioner.write
             site:default'
WHERE client_id = '<your_client_id>';
```

---

### 4.4 Channel Metadata Rename

| Property | Before | After |
|---|---|---|
| Channel name | `DEV_FHIR_Appointment_CRUD` | `DEV_FHIR_Resource_CRUD` |
| Source connector name | `FHIR Appointment Listener` | `FHIR Resource Listener` |
| Description | Routes FHIR Appointment GET + POST + PUT + DELETE... | DEV: Routes FHIR Appointment (CRUD), Patient (CRU), and Practitioner (CRU) to local dev OpenEMR |

---

### 4.5 Empty Search Result Messaging

When a FHIR search returns an empty Bundle (`total === 0`), the postprocessor injects a human-readable `message` field:

```json
{
  "resourceType": "Bundle",
  "total": 0,
  "message": "No patient found with the given parameters"
}
```

---

### 4.6 Query Parameter Forwarding

Query parameters (e.g., `?family=Smith&given=John`) are forwarded from the FHIR Listener to OpenEMR's FHIR API. This enables full search functionality.

**Status:** Working. Tested and verified with `family`, `given`, `birthdate`, `email`, `phone` parameters individually and in combination.

---

## 5. API Reference

All endpoints are served through `http://{oie_host}:7069/fhir/...` with no authentication header required.

### 5.1 Patient Endpoints

| Method | Path | Description |
|---|---|---|
| `GET` | `/fhir/Patient` | List or search patients |
| `GET` | `/fhir/Patient/{uuid}` | Read a single patient by UUID |
| `GET` | `/fhir/Patient/{uuid}/_history/{vid}` | Version read (vread) |
| `POST` | `/fhir/Patient` | Create a new patient (JSON body) |
| `PUT` | `/fhir/Patient/{uuid}` | Update an existing patient (JSON body) |

#### Patient Search Parameters

| Parameter | Type | Example | Description |
|---|---|---|---|
| `family` | `string` | `?family=Smith` | Family (last) name |
| `given` | `string` | `?given=John` | Given (first) name |
| `birthdate` | `date` | `?birthdate=1990-01-15` | Date of birth (YYYY-MM-DD) |
| `email` | `string` | `?email=john@example.com` | Email address |
| `name` | `string` | `?name=John Smith` | Full name search |
| `phone` | `string` | `?phone=555-0100` | Phone number |
| `_id` | `uuid` | `?_id=95f0...` | Resource UUID |

Parameters can be combined: `?family=Smith&given=John&birthdate=1990-01-15&email=john@example.com`

### 5.2 Practitioner Endpoints

| Method | Path | Description |
|---|---|---|
| `GET` | `/fhir/Practitioner` | List or search practitioners |
| `GET` | `/fhir/Practitioner/{uuid}` | Read a single practitioner by UUID |
| `POST` | `/fhir/Practitioner` | Create a new practitioner (JSON body, NPI required) |
| `PUT` | `/fhir/Practitioner/{uuid}` | Update an existing practitioner (JSON body) |

**Note:** Practitioner CREATE requires an NPI identifier:
```json
"identifier": [{"system": "http://hl7.org/fhir/sid/us-npi", "value": "1234567890"}]
```

### 5.3 Appointment Endpoints (Unchanged)

| Method | Path | Description |
|---|---|---|
| `GET` | `/fhir/Appointment` | List or search appointments |
| `GET` | `/fhir/Appointment/{eid}` | Read a single appointment |
| `POST` | `/fhir/Appointment` | Create a new appointment (JSON body) |
| `PUT` | `/fhir/Appointment/{eid}` | Update an existing appointment (JSON body) |
| `DELETE` | `/fhir/Appointment/{eid}` | Delete an appointment |

---

## 6. Request and Response Examples

### 6.1 Create Patient (Full Fields)

**Request:**
```http
POST http://localhost:7069/fhir/Patient HTTP/1.1
Content-Type: application/fhir+json
```

```json
{
  "resourceType": "Patient",
  "name": [
    {
      "use": "official",
      "family": "Smith",
      "given": ["John", "Michael"],
      "prefix": ["Mr."]
    }
  ],
  "gender": "male",
  "birthDate": "1990-05-15",
  "telecom": [
    {"system": "phone", "value": "555-123-4567", "use": "home"},
    {"system": "phone", "value": "555-999-8888", "use": "mobile"},
    {"system": "phone", "value": "555-777-6666", "use": "work"},
    {"system": "email", "value": "john.smith@example.com", "use": "home"}
  ],
  "address": [
    {
      "use": "home",
      "type": "both",
      "line": ["123 Main Street"],
      "city": "Georgetown",
      "state": "KY",
      "postalCode": "40324",
      "country": "US"
    }
  ]
}
```

**Response:**
```json
{"pid": 3, "uuid": "a0fc1aaa-74e0-4173-987e-8ebe00ac9d78"}
```

### 6.2 Patient Search (No Match)

```json
{
  "resourceType": "Bundle",
  "type": "collection",
  "total": 0,
  "message": "No patient found with the given parameters"
}
```

### 6.3 Create Practitioner

```json
{
  "resourceType": "Practitioner",
  "identifier": [
    {"system": "http://hl7.org/fhir/sid/us-npi", "value": "1234567890"}
  ],
  "name": [
    {
      "use": "official",
      "family": "Williams",
      "given": ["Robert"],
      "prefix": ["Dr."]
    }
  ],
  "telecom": [
    {"system": "email", "value": "dr.williams@clinic.com"}
  ]
}
```

---

## 7. Files Changed

| File / Location | Change Type | Description |
|---|---|---|
| `DEV_FHIR_Appointment_CRUD.xml` -- `<resourceMap>` | Modified | Added `Patient` entry (CRU) and `Practitioner` entry (CRUD) |
| `DEV_FHIR_Appointment_CRUD.xml` -- `<name>` | Modified | Channel name changed to `DEV_FHIR_Resource_CRUD` |
| `DEV_FHIR_Appointment_CRUD.xml` -- source transformer | Modified | OAuth scope expanded, query param forwarding added |
| `DEV_FHIR_Appointment_CRUD.xml` -- postprocessor | Modified | Empty Bundle detection and "no results" message |
| OpenEMR DB (`oauth_clients` table) | Modified | `scope` column updated for OAuth client |

### Files NOT Changed

- **No new OpenEMR files created.**
- **No OpenEMR PHP files modified.**
- **No production channel modified.**

---

## 8. Known Issues and Open Items

### 8.1 POST Response Body

**Status:** Known limitation

Patient and Practitioner CREATE (POST) return `{pid, uuid}` / `{id, uuid}` instead of the full FHIR resource. The data is saved correctly -- a subsequent GET returns the full resource. This is a response routing limitation in the OIE FHIR Sender connector.

### 8.2 Practitioner DELETE Not Supported by OpenEMR

**Status:** OpenEMR limitation

OpenEMR's FHIR API returns HTTP 200 with empty body for Practitioner DELETE but does not actually delete the record.

### 8.3 Practitioner CREATE Requires NPI

**Status:** Expected behavior

OpenEMR requires an NPI identifier for practitioner creation. Requests without NPI return a validation error.

---

## 9. Production Deployment Plan

### 9.1 Environment Details

| Property | Development | Production |
|---|---|---|
| OIE Host | localhost (Docker) | `195.26.240.104:8443` |
| OIE Port (FHIR Listener) | 7069 | 7069 |
| OpenEMR Base URL | `http://host.docker.internal:8300` | `https://custom-openemr.doctorsexpress.ky` |

### 9.2 Deployment Steps

1. Create production channel XML with production OAuth credentials and OpenEMR URL.
2. Update the production OAuth client's `scope` in the production OpenEMR database.
3. Deploy to production OIE via REST API or web console.
4. Validate all endpoints.

---

## 10. Appendix: Full Source Transformer Code

See channel XML file `DEV_FHIR_Appointment_CRUD.xml` for complete source transformer, destination connectors, and postprocessor scripts.

---

*Document generated on April 2, 2026.*
*Channel version: OIE 4.5.2 / FHIR R4.*
*Tested: All CRUD operations verified. Query parameter forwarding confirmed working.*
