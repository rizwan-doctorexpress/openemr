# MDM^T02 Document Push - Implementation Documentation ECHELON-241

## Overview

This feature adds **automatic outbound HL7 MDM^T02 (Medical Document Management)** message pushing to OpenEMR. When a document (PDF, image, text file, etc.) is uploaded to any patient's record, OpenEMR automatically generates an MDM^T02 HL7 message containing the document content (Base64-encoded for binary files) and transmits it via **MLLP TCP** to a configured endpoint (OIE/Mirth Connect), which can then forward it to downstream systems like eClinicalWorks (eCW).

Previously, OpenEMR could only **receive** inbound MDM messages (via `receive_hl7_results.inc.php`). This implementation adds the **outbound push** capability.

---

## Data Flow

```
┌──────────────┐    Event      ┌──────────────┐   gen_hl7_mdm  ┌──────────────┐
│  OpenEMR UI  │──────────────>│  MDM Push    │──────────────>│ send_hl7     │
│  (Upload     │  Dispatcher   │  Listener    │   MDM^T02     │ _order()     │
│   PDF/Doc)   │               │              │               │ (MLLP/WHTTP) │
└──────────────┘               └──────────────┘               └──────┬───────┘
                                                                      │ MLLP
                                                                      v
┌──────────────┐   MLLP/TCP   ┌──────────────┐   MLLP/TCP   ┌──────────────┐
│  Mock eCW    │<─────────────│     OIE      │<─────────────│   OpenEMR    │
│  (Port 10099)│              │  CH-E MDM    │              │              │
│              │─────────────>│  (Port 6671) │              │              │
│  ACK^T02     │              │              │              │              │
└──────────────┘              └──────────────┘              └──────────────┘
```

### Step-by-Step Flow

1. **User uploads a document** (PDF, image, etc.) to a patient's record via the OpenEMR UI
2. `C_Document::upload_action_process()` calls `Document::createDocument()` which stores the file and DB record
3. `createDocument()` dispatches `PatientDocumentCreateEvent::EVENT_POST_CREATE` via Symfony EventDispatcher
4. The **MDM push listener** (`mdm_push_on_document_create()`) catches the event
5. **Guard checks** run: Is MDM push enabled? Is a provider configured? Does the category match? Is the patient valid? Is this not a re-push of a received MDM?
6. `gen_hl7_mdm()` builds the **MDM^T02 HL7 message** with segments: MSH, EVN, PID, PV1, TXA, OBX
7. Binary documents (PDF, images) are **Base64-encoded** in the OBX segment using ED (Encapsulated Data) type
8. `send_hl7_order()` transmits the message via **MLLP TCP** to the configured procedure provider endpoint
9. **OIE channel** (CH-E) receives the message on port 6671, logs all segments, and forwards to the destination
10. **Mock eCW server** (or real eCW) receives the forwarded message and returns an ACK^T02

---

## HL7 MDM^T02 Message Structure

### MSH - Message Header
```
MSH|^~\&|<send_app>|<send_fac>|<recv_app>|<recv_fac>|<timestamp>||MDM^T02|<ctrl_id>|P|2.3
```

### EVN - Event Type
```
EVN|T02|<timestamp>
```

### PID - Patient Identification
```
PID|1|<pid>|<pid>||<lname>^<fname>^<mname>||<DOB>|<sex>|||<address>|||<phone_home>|<phone_biz>|
```

### PV1 - Patient Visit
```
PV1|1|O|||||<npi>^<lname>^<fname>
```

### TXA - Transcription Document Header
```
TXA|1|<doc_type>|AP|<datetime>|<provider>|||||||<unique_doc_id>|||||AU
```
- `doc_type`: Category name (e.g., "Lab Report") from the `categories` table
- `unique_doc_id`: Document UUID from OpenEMR
- `AU`: Authenticated (completion status)

### OBX - Observation (Document Content)

**Binary documents (PDF, images):**
```
OBX|1|ED|DOC001^Document Content||Application^PDF^Base64^<base64_data>
```
- Supported subtypes: PDF, JPEG, PNG, TIFF, RTF

**Text documents:**
```
OBX|1|TX|DOC001^Document Content||<text_content>
```

---

## Changes Made

### New Files

#### 1. `src/Events/PatientDocuments/PatientDocumentCreateEvent.php`
Event class fired after document creation.
- Event constant: `EVENT_POST_CREATE = 'document.post.create'`
- Properties: `documentId`, `patientId`, `categoryId`, `filename`, `mimetype`

#### 2. `interface/orders/gen_hl7_mdm.inc.php`
MDM^T02 HL7 message generator.
- Function: `gen_hl7_mdm($document_id, $ppid, &$out)`
- Reuses HL7 helpers from `gen_hl7_order.inc.php`
- Queries: `documents`, `patient_data`, `procedure_providers`, `categories`, `users`

#### 3. `library/mdm_push_listener.php`
Event listener that triggers MDM generation and sending.
- Function: `mdm_push_on_document_create(PatientDocumentCreateEvent $event)`
- Guard checks: enabled, provider valid, category filter, patient > 0, not receiving MDM
- Logs via `EventAuditLogger` (event type: `mdm_doc_push`) and `SystemLogger`

#### 4. `docker/development-easy/test_mllp_mdm_send.php`
Standalone MLLP test script for MDM^T02 messages.

### Modified Files

#### 5. `library/classes/Document.class.php`
- **Constructor**: Registers MDM push listener once via static flag when `$GLOBALS['mdm_push_enabled']` is set
- **`createDocument()`**: Dispatches `PatientDocumentCreateEvent::EVENT_POST_CREATE` after document is stored

#### 6. `library/globals.inc.php`
Added 3 globals in Documents section:

| Setting | Type | Default | Description |
|---------|------|---------|-------------|
| `mdm_push_enabled` | bool | `'0'` | Master enable/disable for MDM push |
| `mdm_push_provider_id` | text | `''` | Procedure provider ID for MDM endpoint |
| `mdm_push_category_ids` | text | `''` | Comma-separated category IDs (empty = ALL) |

#### 7. `interface/orders/receive_hl7_results.inc.php`
Added infinite-loop prevention in `rhl7FlushMDM()`:
- Sets `$GLOBALS['_mdm_receiving_in_progress'] = true` before `createDocument()`
- Clears it after processing
- Prevents inbound MDM from triggering outbound push

---

## Configuration Guide

### 1. Create a Procedure Provider for MDM

Go to **Procedures > Providers > Add New**:

| Field | Value |
|-------|-------|
| Name | `MDM Push Endpoint` |
| Protocol | `MLLP` |
| Remote Host | `host.docker.internal:6671` |
| Sending App | Your app ID (e.g., `123`) |
| Sending Facility | Your facility ID (e.g., `openemr`) |
| Receiving App | Target app ID (e.g., `12`) |
| Receiving Facility | Target facility ID (e.g., `eCW`) |
| DorP | `P` (Production) |

Note the **ppid** (procedure provider ID) after saving.

### 2. Enable MDM Push in Globals

Go to **Administration > Globals > Documents**:

| Setting | Value |
|---------|-------|
| Enable MDM Document Push | **Checked** |
| MDM Push Procedure Provider ID | The ppid from step 1 (e.g., `2`) |
| MDM Push Category IDs | Leave **empty** for all categories |

### 3. Upload a Document

Upload any document to a patient record. The MDM^T02 message is automatically generated and pushed.

---

## OIE Channel: CH-E MDM Documents

**File**: `oie/channels/CH-E_MLLP_MDM_Documents_OpenEMR_Receiver.xml`

| Property | Value |
|----------|-------|
| Channel ID | `ch-e-mllp-mdm-docs-openemr` |
| Source | TCP Listener (MLLP) on port **6671** |
| Destination | TCP Sender (MLLP) to `host.docker.internal:10099` |
| Data Type | HL7V2 |

The source transformer logs all MDM segments (MSH, EVN, PID, PV1, TXA, OBX). The destination forwards the raw HL7 to the mock eCW server or real endpoint.

---

## Testing

### Upload a Document
Upload a PDF to a patient and check:

```bash
# OIE channel logs
docker logs oie 2>&1 | grep "\[CH-E\]" | tail -20

# OpenEMR container logs (check for PHP errors)
docker logs development-easy-openemr-1 2>&1 | tail -30
```

### Standalone MLLP Test
```bash
php docker/development-easy/test_mllp_mdm_send.php host.docker.internal 6671
```

### Mock eCW Server
```bash
cd healthcare_setup/scripts/
python3 mock_ecw_mllp_server.py
# Listens on port 10099, accepts both ORM^O01 and MDM^T02
```

---

## Troubleshooting

### Document uploaded but no MDM push
- Verify globals: `mdm_push_enabled` = true, `mdm_push_provider_id` has valid ppid
- If `mdm_push_category_ids` is set, ensure the upload category is in the list
- Check OpenEMR container logs for PHP errors

### PHP Fatal Error: Failed opening required 'code_types.inc.php'
The `$webserver_root` global is not set. Both `gen_hl7_mdm.inc.php` and `mdm_push_listener.php` initialize it as a fallback.

### Infinite loop (inbound MDM triggers outbound MDM)
The `$GLOBALS['_mdm_receiving_in_progress']` flag in `rhl7FlushMDM()` prevents this.
