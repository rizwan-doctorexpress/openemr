# FHIR DocumentReference CRUD Implementation

## Overview

Adds full CRUD support for FHIR DocumentReference resources in OpenEMR, enabling document management (upload, list, download, update metadata, delete) through the FHIR API and two OIE channels:

- **FHIR CRUD Channel (port 7069):** Handles all FHIR JSON operations (GET/POST/PUT/DELETE) using FHIR Listener + FHIR Sender. Accepts base64-encoded file content in FHIR JSON payloads.
- **Document Upload Channel (port 7059):** Handles multipart file uploads using HTTP Listener + FHIR Sender. Accepts form-data with a file picker, parses the multipart body, converts to FHIR DocumentReference JSON with base64 content, acquires an OAuth token, and forwards to OpenEMR.

## OpenEMR Endpoints

### Upload Document (POST)
```
POST /fhir/DocumentReference
```

**Request Body:**
```json
{
  "resourceType": "DocumentReference",
  "status": "current",
  "subject": {"reference": "Patient/<uuid>"},
  "category": [{"text": "Lab Report"}],
  "content": [{
    "attachment": {
      "contentType": "application/pdf",
      "title": "lab-results.pdf",
      "data": "<base64-encoded-content>"
    }
  }]
}
```

**Response:** 200/201 with the FHIR DocumentReference resource including its UUID and Binary download URL.

**Response Example:**
```json
{
  "id": "a17cee9a-ad34-442c-91d7-bca0f6eb5277",
  "resourceType": "DocumentReference",
  "status": "current",
  "category": [{"text": "Lab Report"}],
  "subject": {"reference": "Patient/a1605696-111b-4a15-8f99-95ee188ad7d8", "type": "Patient"},
  "content": [{
    "attachment": {
      "contentType": "text/plain",
      "url": "https://localhost:9300/apis/default/fhir/Binary/a17cee9a-ad34-442c-91d7-bca0f6eb5277",
      "title": "test-document.txt"
    }
  }]
}
```

### Upload Document via File Picker (Multipart — port 7059)
```
POST http://localhost:7059/upload/
Content-Type: multipart/form-data
```

**Form fields:**
| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `file` | file | Yes | The file to upload (use Postman file picker or `curl -F`) |
| `patient` | text | Yes | Patient UUID |
| `category` | text | No | Category name (default: "Medical Record") |
| `title` | text | No | Custom filename (default: original filename) |
| `replaces` | text | No | UUID of document to supersede |

**curl example:**
```bash
curl -X POST "http://localhost:7059/upload/" \
  -F "patient=a1605696-111b-4a15-8f99-95ee188ad7d8" \
  -F "category=Lab Report" \
  -F "title=blood-work.pdf" \
  -F "file=@/path/to/blood-work.pdf;type=application/pdf"
```

**Important:** The URL must end with a trailing slash (`/upload/`).

**Response:** Same as the FHIR JSON POST — returns the created DocumentReference with UUID and Binary download URL.

### Search/List Documents (GET)

All search endpoints return a FHIR Bundle of DocumentReference resources.

| Endpoint | Description |
|----------|-------------|
| `GET /fhir/DocumentReference` | All documents in the system |
| `GET /fhir/DocumentReference?patient={uuid}` | All documents for a specific patient |
| `GET /fhir/DocumentReference?category=Lab_Report` | All documents in a category (all patients) |
| `GET /fhir/DocumentReference?patient={uuid}&category=Lab_Report` | Patient documents filtered by category |
| `GET /fhir/DocumentReference?date=ge2026-01-01&date=le2026-12-31` | Documents by date range |
| `GET /fhir/DocumentReference?patient={uuid}&date=ge2026-04-01&date=le2026-04-30` | Patient documents by date range |
| `GET /fhir/DocumentReference?patient={uuid}&category=Lab_Report&date=ge2026-01-01&date=le2026-12-31` | Patient + category + date range |
| `GET /fhir/DocumentReference/{uuid}` | Single document metadata by UUID |

**Category filter notes:**
- Underscores are automatically converted to spaces: `Lab_Report` → `Lab Report`
- Spaces also work with URL encoding: `category=Lab%20Report`
- Single-word categories work as-is: `category=CCD`

### List Available Categories
```
GET /fhir/DocumentReference/categories
```

Returns all top-level category folders (no subfolders). Folders that contain subfolders have `has_children: true`.

**Response:**
```json
{
  "categories": [
    {"id": 2, "name": "Lab Report", "has_children": false, "codes": null},
    {"id": 3, "name": "Medical Record", "has_children": false, "codes": null},
    {"id": 4, "name": "Patient Information", "has_children": true, "codes": null},
    {"id": 50, "name": "Chart Documents", "has_children": false, "codes": "CD"}
  ],
  "total": 39
}
```

Use the `name` field when uploading documents (in `category[0].text`). The `id` is the internal OpenEMR category ID.

### Get Category Children
```
GET /fhir/DocumentReference/categories?id={categoryId}
```

Returns a specific category and its direct children. Use this to drill into folders where `has_children: true`.

**Response:**
```json
{
  "id": 4,
  "name": "Patient Information",
  "children": [
    {"id": 5, "name": "Patient ID card", "has_children": false, "codes": null},
    {"id": 10, "name": "Patient Photograph", "has_children": false, "codes": null}
  ]
}
```

### Download Document Content (GET Binary)
```
GET /fhir/Binary/{document-uuid}
```

Returns the raw file content with appropriate Content-Type header.

### Update Document — Three Approaches

#### Approach A: Metadata Only (PUT — no file change)
```
PUT /fhir/DocumentReference/{uuid}
```

Omit the `data` field. Only the title and/or category are updated; the actual file content remains unchanged. Same UUID, same file.

**Update title only:**
```json
{
  "resourceType": "DocumentReference",
  "status": "current",
  "subject": {"reference": "Patient/<uuid>"},
  "content": [{"attachment": {"title": "new-filename.pdf"}}]
}
```

**Update category only:**
```json
{
  "resourceType": "DocumentReference",
  "status": "current",
  "subject": {"reference": "Patient/<uuid>"},
  "category": [{"text": "Medical Record"}]
}
```

**Update both title and category:**
```json
{
  "resourceType": "DocumentReference",
  "status": "current",
  "subject": {"reference": "Patient/<uuid>"},
  "category": [{"text": "Medical Record"}],
  "content": [{"attachment": {"title": "renamed-document.pdf"}}]
}
```

**Response:** 200 OK with the updated FHIR DocumentReference resource.

#### Approach B: Replace In-Place (PUT — overwrite file)
```
PUT /fhir/DocumentReference/{uuid}
```

Include the `data` field with new base64-encoded content. The actual file on disk (or CouchDB) is overwritten. The document keeps the same UUID and download URL.

```json
{
  "resourceType": "DocumentReference",
  "status": "current",
  "subject": {"reference": "Patient/<uuid>"},
  "category": [{"text": "Lab Report"}],
  "content": [{
    "attachment": {
      "contentType": "application/pdf",
      "title": "updated-lab-results.pdf",
      "data": "<new-base64-encoded-content>"
    }
  }]
}
```

Calls `Document::replaceContent()` which overwrites the file at its existing storage path.

**Response:** 200 OK with the updated FHIR DocumentReference resource.

#### Approach C: Supersede (POST — keep old, create new)
```
POST /fhir/DocumentReference
```

Creates a **new** document and soft-deletes the old one. The old document stays in the system with `status: entered-in-error` for audit trail. The new document gets a fresh UUID.

Uses `relatesTo` with `code: "replaces"` to reference the old document.

**Via FHIR JSON (port 7069):**
```json
{
  "resourceType": "DocumentReference",
  "status": "current",
  "subject": {"reference": "Patient/<uuid>"},
  "category": [{"text": "Lab Report"}],
  "relatesTo": [{
    "code": "replaces",
    "target": {"reference": "DocumentReference/<old-document-uuid>"}
  }],
  "content": [{
    "attachment": {
      "contentType": "application/pdf",
      "title": "lab-results-v2.pdf",
      "data": "<base64-encoded-content>"
    }
  }]
}
```

**Via multipart file upload (port 7059):**
```bash
curl -X POST "http://localhost:7059/upload/" \
  -F "patient=<patient-uuid>" \
  -F "category=Lab Report" \
  -F "title=lab-results-v2.pdf" \
  -F "replaces=<old-document-uuid>" \
  -F "file=@/path/to/new-file.pdf;type=application/pdf"
```

**What happens:**
1. New document is created with the uploaded content
2. Old document (referenced by `replaces`) is soft-deleted via `Document::process_deleted()`
3. GET on old UUID now returns `status: "entered-in-error"`
4. GET on new UUID returns `status: "current"`

**Response:** 200 OK with the new FHIR DocumentReference resource (new UUID).

#### When to use which approach

| Approach | UUID changes? | Old file kept? | Audit trail? | Use case |
|----------|--------------|----------------|-------------|----------|
| A. Metadata Only | No | Yes (unchanged) | No | Fix a typo in filename, recategorize |
| B. Replace In-Place | No | No (overwritten) | No | Correct a file (e.g., wrong scan) |
| C. Supersede | Yes (new UUID) | Yes (soft-deleted) | Yes | New version of a document, need history |

### Delete Document (DELETE)
```
DELETE /fhir/DocumentReference/{uuid}
```

**Response:**
```json
{"message": "DocumentReference deleted"}
```

Soft deletes the document (sets `deleted=1`). Subsequent GET returns `status: "entered-in-error"`.

## Postman Collection

A Postman collection is available at:
```
/Users/apple/Desktop/FHIR_DocumentReference_CRUD.postman_collection.json
```

Import into Postman and set the collection variables:
- `baseUrl`: `http://localhost:7069/fhir` (OIE FHIR CRUD channel)
- `uploadUrl`: `http://localhost:7059` (OIE Document Upload channel)
- `patientUuid`: patient UUID to test with (default: Abraham Khan)
- `documentUuid`: auto-set after running any POST request
- `openemrUrl`: `https://localhost:9300/apis/default/fhir` (direct OpenEMR API)

## Files Modified

### OpenEMR

| File | Changes |
|------|---------|
| `_rest_routes.inc.php` | Added POST, PUT, DELETE routes + GET `/DocumentReference/categories` endpoint |
| `src/RestControllers/FHIR/FhirDocumentReferenceRestController.php` | Added `post()`, `patch()`, `delete()` methods |
| `src/Services/FHIR/FhirDocumentReferenceService.php` | Overrode `insert()`, `update()` to delegate to patient document service; fixed category search fallback |
| `src/Services/FHIR/DocumentReference/FhirPatientDocumentReferenceService.php` | Added `parseFhirResource()`, `insertOpenEMRRecord()`, `updateOpenEMRRecord()`, helper methods; added `category` search parameter with underscore-to-space conversion |

### OIE Channels

| File | Changes |
|------|---------|
| `DEVSERVER_FHIR_Resource_CRUD.xml` | Added DocumentReference (CRUD) and Binary (R) to resource map; added OAuth scopes; added empty-result resource names; increased POST timeout to 60s |
| `DEVSERVER_Document_Upload.xml` | **New channel.** HTTP Listener on port 7059 accepts multipart/form-data, source transformer parses multipart body to extract form fields + file content, base64 encodes file, builds FHIR DocumentReference JSON. Destination transformer acquires OAuth token. FHIR Sender POSTs to OpenEMR. |

## Category Mapping

When uploading documents, the `category[0].text` field is matched against the OpenEMR `categories` table:
- Exact match first (e.g., "Lab Report")
- Then case-insensitive match with underscores replaced by spaces (e.g., "Lab_Report" → "Lab Report")
- Default category: Medical Record (id=3) if none specified or no match found

When searching by category:
- Underscores in filter values are automatically converted to spaces (e.g., `?category=Lab_Report` matches "Lab Report")
- Both `category=Lab_Report` and `category=Lab%20Report` work identically

## OAuth Scopes

The following scopes are used (already registered in OpenEMR's ScopeRepository):
- `user/DocumentReference.read` — search, read, list categories
- `user/DocumentReference.write` — create, update, delete
- `user/Binary.read` — download document content

**Note:** These scopes must be added to the OAuth client's registered scopes in the `oauth_clients` table for token issuance.

## Size Considerations

- Base64 encoding adds ~33% overhead (10MB file → ~13MB JSON payload)
- Handles files up to ~20MB with default PHP settings
- POST destination timeout set to 60s (up from 30s) for large uploads

## Architecture

```
FHIR JSON requests:
  Echelon → OIE FHIR Listener (port 7069) → FHIR Sender → OpenEMR FHIR API (port 9300)

Multipart file uploads:
  Echelon → OIE HTTP Listener (port 7059) → Parse multipart → Build FHIR JSON
          → OAuth token → FHIR Sender → OpenEMR FHIR API (port 9300)

FhirDocumentReferenceRestController
  ├── post()    → service.insert()
  ├── patch()   → service.update()
  └── delete()  → Document::getDocumentForUuid() → process_deleted()

FhirDocumentReferenceService (dispatcher)
  ├── insert()  → delegates to FhirPatientDocumentReferenceService
  ├── update()  → delegates to FhirPatientDocumentReferenceService
  └── getAll()  → searches all mapped services (clinical notes + patient docs)

FhirPatientDocumentReferenceService
  ├── parseFhirResource()       — FHIR JSON → OpenEMR array
  ├── insertOpenEMRRecord()     — Document::createDocument()
  ├── updateOpenEMRRecord()     — Document::set_name/persist, update category
  ├── searchForOpenEMRRecords() — category underscore→space conversion
  └── parseOpenEMRRecord()      — OpenEMR array → FHIR JSON (existing)
```

## Tested Scenarios

All operations tested end-to-end through OIE channels:

**FHIR CRUD Channel (port 7069):**

| # | Operation | Status |
|---|-----------|--------|
| 1 | POST - Upload document (text/plain, base64 JSON) | PASS |
| 2 | GET - List all documents | PASS (50+ docs) |
| 3 | GET - Documents by patient | PASS |
| 4 | GET - Documents by category (all patients) | PASS |
| 5 | GET - Documents by patient + category | PASS |
| 6 | GET - Documents by date range | PASS |
| 7 | GET - Documents by patient + date range | PASS |
| 8 | GET - Documents by patient + category + date range | PASS |
| 9 | GET - Single document by UUID | PASS |
| 10 | GET - Binary (download file content) | PASS |
| 11 | GET - List categories | PASS (58 categories) |
| 12 | PUT - Update document title | PASS |
| 13 | PUT - Update document category | PASS |
| 14 | DELETE - Soft delete document | PASS |
| 15 | GET - Verify deleted shows entered-in-error | PASS |

**Document Upload Channel (port 7059):**

| # | Operation | Status |
|---|-----------|--------|
| 16 | POST - Multipart file upload (text/plain via curl -F) | PASS |
| 17 | POST - Multipart file upload (Postman file picker) | PASS |

## OIE Channel Deployment

### Docker Port Mappings

Ensure these ports are mapped in `docker-compose.yml` for the `oie` service:
- `7059:7059` — Document Upload channel (HTTP Listener, multipart)
- `7069:7069` — FHIR CRUD channel (FHIR Listener, JSON)

### Channel Deployment Flow

When updating an OIE channel, always follow this exact sequence:

1. **Delete** the channel via API: `DELETE https://localhost:8443/api/channels/{channelId}`
2. **Import** the channel XML: `POST https://localhost:8443/api/channels` with XML body
3. **Deploy** the channel: `POST https://localhost:8443/api/channels/{channelId}/_deploy`
4. **Restart OIE** container: `docker restart oie`

If import fails with 500, restart `oie_db` first (`docker restart oie_db`), wait for healthy, then restart `oie` to get fresh DB connections, and retry the import.

### Channel Files

```
channels/DEVSERVER_FHIR_Resource_CRUD.xml    — Port 7069, FHIR Listener/Sender
channels/DEVSERVER_Document_Upload.xml       — Port 7059, HTTP Listener/FHIR Sender
```

### Document Upload Channel Details

| Component | Config |
|-----------|--------|
| Source | HTTP Listener, port 7059, contextPath `/upload`, parseMultipart=true |
| Source Data Type | RAW (multipart body) |
| Source Transformer | JavaScript: parses multipart boundary, extracts form fields + file bytes, base64 encodes, builds FHIR DocumentReference JSON, stores in `channelMap.fhirPayload` |
| Destination Transformer | JavaScript: acquires OAuth token via password grant, stores in `channelMap.authHeader` |
| Destination | FHIR Sender, POST to `http://host.docker.internal:8300/apis/default/fhir/DocumentReference`, content=`${fhirPayload}`, Authorization=`${authHeader}` |
| Destination Data Type | RAW (content comes from channelMap variable, not message body) |
