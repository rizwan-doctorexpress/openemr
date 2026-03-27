# OpenEMR Custom - Doctors Express

Custom OpenEMR fork with HL7 integration enhancements and FHIR API extensions. Built on top of the [official OpenEMR](https://github.com/openemr/openemr) codebase with custom features for outbound HL7 messaging (ORM^O01 lab orders, MDM^T02 document push) and FHIR Appointment CRUD operations.

---

## Prerequisites

- **Docker** and **Docker Compose** (v2+)
- **Git**

---

## Quick Start

```bash
# 1. Clone the repo
git clone git@github.com:Doctors-Express/openemr-custom.git
cd openemr-custom

# 2. Switch to the latest working branch
git checkout feature/mdm-document-push

# 3. Start OpenEMR
cd docker/development-easy
docker compose up -d

# 4. Wait ~60 seconds, then open:
#    http://localhost:8300
#    Login: admin / pass
```

---

## Pull Latest Changes

```bash
cd openemr-custom
git checkout feature/mdm-document-push
git pull origin feature/mdm-document-push

# Restart to pick up code changes
cd docker/development-easy
docker compose restart
```

---

## Access

| URL | Purpose | Credentials |
|-----|---------|-------------|
| `http://localhost:8300` | OpenEMR Web UI | `admin` / `pass` |
| `https://localhost:9300` | OpenEMR Web UI (HTTPS) | `admin` / `pass` |

---

## Custom Features

### 1. HL7 ORM^O01 Lab Order Push

MLLP and WHTTP protocol support for sending procedure orders to external systems.

- Sends HL7 ORM^O01 messages when lab orders are created
- Supports both **MLLP** (TCP) and **WHTTP** (HTTP POST) protocols
- Configurable via Procedure Providers

See [`LAB_ORDERS_PUSH.md`](LAB_ORDERS_PUSH.md) for details.

### 2. HL7 MDM^T02 Document Push

Automatic outbound document push when files are uploaded to patient records.

- Generates MDM^T02 HL7 messages on document upload
- Base64-encodes binary documents (PDF, images) in OBX segment
- Configurable via OpenEMR Globals (enable/disable, provider ID, category filter)

See [`MDM_DOCUMENT_PUSH.md`](MDM_DOCUMENT_PUSH.md) for details.

### 3. FHIR Appointment CRUD API

Full FHIR R4 Appointment resource support with Create, Read, Update, and Delete operations. Extends the existing read-only FHIR Appointment endpoint with write capabilities.

**Standard REST API endpoints:**

| Method | Endpoint | Description |
|--------|----------|-------------|
| `GET` | `/api/patient/{pid}/appointment` | List appointments |
| `POST` | `/api/patient/{pid}/appointment` | Create appointment |
| `PUT` | `/api/patient/{pid}/appointment/{eid}` | Update appointment |
| `DELETE` | `/api/patient/{pid}/appointment/{eid}` | Delete appointment |

**FHIR R4 API endpoints:**

| Method | Endpoint | Description |
|--------|----------|-------------|
| `GET` | `/fhir/Appointment` | Search appointments |
| `GET` | `/fhir/Appointment/{uuid}` | Read single appointment |
| `POST` | `/fhir/Appointment` | Create appointment (FHIR resource) |
| `PUT` | `/fhir/Appointment/{uuid}` | Update appointment (FHIR resource) |
| `DELETE` | `/fhir/Appointment/{uuid}` | Delete appointment |

**FHIR-to-OpenEMR field mapping:**

| FHIR Field | OpenEMR Field | Notes |
|------------|---------------|-------|
| `status` | `pc_apptstatus` | booked=confirmed, pending, arrived, etc. |
| `appointmentType.coding.code` | `pc_catid` | Calendar category constant ID |
| `start` | `pc_eventDate` + `pc_startTime` | ISO 8601 datetime |
| `minutesDuration` | `pc_duration` | Converted to seconds |
| `comment` | `pc_hometext` | Free-text notes |
| `participant[Patient]` | `pid` | Patient UUID reference |
| `participant[Practitioner]` | `pc_aid` | Provider UUID reference |
| `participant[Location]` | `pc_facility` | Facility UUID reference |

**OIE Channel:** `DEV_FHIR_Appointment_CRUD` (port 7069) — proxies FHIR CRUD requests through OIE with OAuth2 authentication.

**Files modified:**
- `src/Services/AppointmentService.php` — Added `update()` and `getAppointmentByUuid()`
- `src/Services/FHIR/FhirAppointmentService.php` — Implemented `parseFhirResource()`, `insertOpenEMRRecord()`, `updateOpenEMRRecord()` + UUID resolvers
- `src/RestControllers/AppointmentRestController.php` — Added `put()` method
- `src/RestControllers/FHIR/FhirAppointmentRestController.php` — Added `post()`, `patch()`, `delete()` methods
- `_rest_routes.inc.php` — Registered PUT, POST, PUT, DELETE routes

---

## Procedure Provider Configuration

HL7 message exchange requires configuring **Procedure Providers** in OpenEMR:

1. Go to **Procedures > Providers > Add New**
2. Configure the endpoint:

| Field | Description | Example |
|-------|-------------|---------|
| Name | Descriptive name | `Lab Orders Endpoint` |
| Protocol | `MLLP` or `WHTTP` | `MLLP` |
| Remote Host | Target host:port | `192.168.1.100:6671` |
| Sending App | Your application ID | `OpenEMR` |
| Sending Facility | Your facility ID | `DoctorsExpress` |
| Receiving App | Target application ID | `TargetApp` |
| Receiving Facility | Target facility ID | `TargetFacility` |
| DorP | Processing mode | `P` (Production) |

---

## MDM Push Globals

Go to **Administration > Globals > Documents**:

| Setting | Description | Default |
|---------|-------------|---------|
| Enable MDM Document Push | Master on/off for auto-push | Disabled |
| MDM Push Procedure Provider ID | Which provider endpoint to use | (none) |
| MDM Push Category IDs | Comma-separated category IDs (empty = all) | (all) |

---

## Branch Strategy

```
main
 |
 |-- feature/lab-orders-push                        <- MLLP/WHTTP protocol for procedure orders
 |       PR #1 -> main
 |
 |-- feature/mdm-document-push                      <- Auto-push documents as MDM^T02
 |       PR #2 -> main
 |
 +-- Appointment-fhir-custom-Crud-echelon-244       <- FHIR Appointment CRUD (POST/PUT/DELETE)
         PR #3 -> main
```

| Branch | Description | Documentation |
|--------|-------------|---------------|
| `main` | Clean OpenEMR codebase + setup guide | This README |
| `feature/lab-orders-push` | MLLP and WHTTP protocol support for HL7 ORM^O01 lab orders | `LAB_ORDERS_PUSH.md` |
| `feature/mdm-document-push` | Automatic MDM^T02 document push on file upload | `MDM_DOCUMENT_PUSH.md` |
| `Appointment-fhir-custom-Crud-echelon-244` | FHIR Appointment CRUD API (create, update, delete) | This README (Section 3) |

---

## Useful Commands

```bash
# Check OpenEMR container logs
docker logs development-easy-openemr-1 -f

# Restart OpenEMR
cd docker/development-easy && docker compose restart

# Stop OpenEMR
cd docker/development-easy && docker compose down

# Rebuild (after Dockerfile changes)
cd docker/development-easy && docker compose up -d --build
```
