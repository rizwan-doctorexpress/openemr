# MDM Document Update Flow - Implementation Documentation

## Overview

This document covers the **document update/replacement flow** added on top of the existing MDM^T02 document push feature. When a document is replaced in OpenEMR (via the custom Replace button), the system now sends an **MDM^T02** message with the **same TXA.12 unique document ID** as the original upload, allowing eClinicalWorks (eCW) to overwrite the existing document.

Previously, document replacements attempted to send MDM^T10 messages, which eCW does not support on their inbound interface. Per guidance from the eCW team (Sophia Bonner), the correct approach is:

> *"We look for the accession ID in TXA.12. If the same accession/report ID is sent in TXA.12, we will overwrite."*

---

## Data Flow

```
┌──────────────┐  Replace   ┌──────────────┐   MDM^T02    ┌──────────────┐
│  OpenEMR UI  │──────────>│  MDM Push    │────────────>│ send_hl7     │
│  (Replace    │  Event     │  Listener    │  Same UUID   │ _order()     │
│   Document)  │            │  (T02 mode)  │  in TXA.12   │ (MLLP)       │
└──────────────┘            └──────────────┘              └──────┬───────┘
                                                                  │ MLLP
                                                                  v
┌──────────────┐   MLLP    ┌──────────────┐   MLLP      ┌──────────────┐
│     eCW      │<──────────│     OIE      │<────────────│   OpenEMR    │
│  (Overwrites │           │  CH-E MDM    │             │              │
│   by TXA.12) │           │  (Port 6671) │             │              │
└──────────────┘           └──────────────┘             └──────────────┘
```

### How Document Overwrite Works

1. **Initial Upload**: User uploads a PDF to a patient → OpenEMR sends MDM^T02 with UUID `abc123...` in TXA.12 → eCW stores the document
2. **Replacement**: User clicks Replace on the same document → OpenEMR sends another MDM^T02 with the **same** UUID `abc123...` in TXA.12 → eCW matches on TXA.12 and **overwrites** the original

The key is that `TXA.12` (Unique Document Number) uses the **OpenEMR document UUID**, which is preserved when a document's file content is replaced via `Document::replaceContent()`.

---

## Changes Made (PR #24)

### 1. `library/mdm_push_listener.php`

**Change**: Document replacement now sends `MDM^T02` instead of `MDM^T10`.

```php
// Before (line 172):
$err = gen_hl7_mdm($event->getDocumentId(), $ppid, $hl7_out, 'MDM^T10');

// After:
$err = gen_hl7_mdm($event->getDocumentId(), $ppid, $hl7_out, 'MDM^T02');
```

**Why**: eCW's inbound interface only supports MDM^T02. Document identity is determined by TXA.12, not by message type. Sending T10 was causing failures on the eCW side.

---

### 2. `library/hl7_template_engine.inc.php`

**Change**: Strip hyphens from UUID used in TXA.12 to comply with eCW's 35-character limit.

```php
// Before:
$unique_doc_id = UuidRegistry::uuidToString($doc_uuid);
// Result: "550e8400-e29b-41d4-a716-446655440000" (36 chars - exceeds limit)

// After:
$unique_doc_id = str_replace('-', '', UuidRegistry::uuidToString($doc_uuid));
// Result: "550e8400e29b41d4a716446655440000" (32 chars - within limit)
```

**Why**: Per eCW HL7 Reports Inbound Specification (Aug 2022), TXA.12 has a maximum length of **35 characters**. Standard UUIDs with hyphens are 36 characters, exceeding this limit.

---

### 3. `sql/patch_hl7_templates.sql`

**Change**: Added `{pp.api_key_value}` placeholder in MSH-8 (Security field) of the default template.

```
Before: ...{sys.timestamp}||MDM^T02...
After:  ...{sys.timestamp}|{pp.api_key_value}|MDM^T02...
```

**Why**: The OIE channel (CH-E) validates API keys from MSH-8. Without this placeholder, messages were rejected with "invalid/missing API key in MSH-8".

---

### 4. `sql/patch_mdm_push_migration.sql` (New File)

Complete database migration script for environments that don't have the MDM push tables yet (e.g., dev-openemr.doctorsexpress.ky). Creates:

1. **`api_key_name` and `api_key_value` columns** on `procedure_providers` table
2. **`hl7_message_templates` table** with full schema
3. **Default MDM^T02 template** (with API key in MSH-8)
4. **Default MDM^T10 template** (for reference/future use)

The script is **idempotent** — safe to run multiple times (uses `IF NOT EXISTS` and `INSERT ... WHERE NOT EXISTS`).

---

## TXA.12 - Unique Document Number

This is the critical field for document identity in eCW.

| Aspect | Value |
|--------|-------|
| **Source** | OpenEMR document UUID (from `documents.uuid`) |
| **Format** | 32-character hex string (UUID without hyphens) |
| **Example** | `550e8400e29b41d4a716446655440000` |
| **Preserved on replace** | Yes — `Document::replaceContent()` keeps the same UUID |
| **eCW max length** | 35 characters |

### How eCW Uses TXA.12

- On **first receive**: eCW stores the document and indexes it by TXA.12 value
- On **subsequent receive with same TXA.12**: eCW overwrites the existing document (if overwrite mode is enabled)
- If eCW is in **append mode**: A new document is created alongside the old one (duplicates)

---

## API Key Authentication (MSH-8)

The OIE channel validates an API key from the MSH-8 (Security) field of incoming MLLP messages.

| Configuration | Location | Value |
|---------------|----------|-------|
| API Key Name | Procedure Provider → `api_key_name` | `X-API-Key` |
| API Key Value | Procedure Provider → `api_key_value` | `pmp-fhir-xK9mNqR7sLwJ4hYcB3n` |
| Template Placeholder | HL7 template MSH-8 | `{pp.api_key_value}` |
| OIE Config Map Key | `fhir_channel_api_key` | `pmp-fhir-xK9mNqR7sLwJ4hYcB3n` |

The API key is placed in MSH-8 by the template engine and stripped by the OIE channel before forwarding to eCW.

---

## eCW Configuration Requirement

For document overwrite to work, eCW must be configured in **overwrite mode** (not append mode):

- **Overwrite mode**: When TXA.12 matches an existing document, eCW replaces the old file with the new one
- **Append mode**: When TXA.12 matches, eCW creates a **new** document alongside the old one (results in duplicates)

This is an **eCW-side setting** that must be confirmed/enabled by the eCW team. During testing, we observed eCW creating duplicate documents with the same TXA.12, indicating append mode was active.

---

## DevOps Setup Guide

### For New Environments (e.g., dev-openemr)

1. **Run the migration script**:
   ```sql
   source /path/to/sql/patch_mdm_push_migration.sql;
   ```

2. **Configure the Procedure Provider** (Administration > Procedures > Providers):

   | Field | Value |
   |-------|-------|
   | Name | `MDM Push Endpoint` |
   | Protocol | `MLLP` |
   | Remote Host | `195.26.240.104:6671` |
   | Sending App | `123` |
   | Sending Facility | `openemr` |
   | Receiving App | `12` |
   | Receiving Facility | `eCW` |
   | DorP | `P` |
   | API Key Name | `X-API-Key` |
   | API Key Value | `pmp-fhir-xK9mNqR7sLwJ4hYcB3n` |

3. **Enable MDM Push in Globals** (Administration > Globals > Documents):

   | Setting | Value |
   |---------|-------|
   | Enable MDM Document Push | Checked |
   | MDM Push Procedure Provider ID | `<ppid from step 2>` |
   | MDM Push Category IDs | Empty (all categories) or specific IDs |

4. **Deploy CH-E channel on OIE** (port 6671 must be exposed in Docker)

---

## Testing the Update Flow

### Step 1: Upload a Document
1. Go to a patient's record in OpenEMR
2. Upload a PDF document to any category
3. Verify in OIE logs that MDM^T02 was sent:
   ```bash
   docker logs oie 2>&1 | grep "\[CH-E\]" | tail -10
   ```
4. Confirm the document appears in eCW

### Step 2: Replace the Document
1. Go to the same document in OpenEMR
2. Click the **Replace** button and upload a new PDF
3. Verify in OIE logs that another MDM^T02 was sent with the **same TXA.12 UUID**
4. Confirm eCW **overwrites** the original document (not creates a duplicate)

### Verifying TXA.12 Consistency
Both the upload and replace messages should have identical TXA.12 values. Check OIE channel logs:
```
Upload:  TXA|1|...|...|...|...|...|...|...|...|...|550e8400e29b41d4a716446655440000|...
Replace: TXA|1|...|...|...|...|...|...|...|...|...|550e8400e29b41d4a716446655440000|...
                                                     ^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
                                                     Same UUID = eCW overwrites
```

---

## Troubleshooting

### eCW Creates Duplicate Documents Instead of Overwriting
- **Cause**: eCW is in append mode
- **Fix**: Contact eCW team to enable overwrite mode for the inbound MDM interface

### API Key Rejection ("invalid/missing API key in MSH-8")
- **Cause**: Template missing `{pp.api_key_value}` in MSH-8, or `api_key_value` not set on procedure provider
- **Fix**: Verify the HL7 template has `{pp.api_key_value}` in MSH-8 position, and the procedure provider has the correct API key value

### OutOfMemoryError on OIE Channel
- **Cause**: Large PDFs (>5MB) produce Base64 content exceeding OIE's Java heap when logged in the source transformer
- **Fix**: Use smaller PDFs (<1MB) for testing, or increase OIE Java heap size

### Document Replace Button Not Visible
- **Cause**: The Replace button is a custom addition (not in upstream OpenEMR)
- **Location**: `controllers/C_Document.class.php` → `replace_action_process()` method
- The replace preserves the document UUID, which is critical for TXA.12 matching

---

## HL7 Message Example

### Upload (First Send)
```
MSH|^~\&|123|openemr|12|eCW|20260415120000|pmp-fhir-xK9mNqR7sLwJ4hYcB3n|MDM^T02|CTRL001|P|2.3
EVN|T02|20260415120000
PID|1|42|42||Smith^John^M||19850315|M|||123 Main St^^Anytown^NY^12345||5551234567|5559876543
PV1|1|O|||||1234567890^Jones^Sarah
TXA|1|LAB^Lab Report|AP|20260415|1234567890^Jones^Sarah|20260415||||||550e8400e29b41d4a716446655440000||||report.pdf|AU
OBX|1|ED|DOC001^Document Content||report.pdf^Application^PDF^Base64^JVBERi0xLjQK...
```

### Replace (Second Send - Same TXA.12)
```
MSH|^~\&|123|openemr|12|eCW|20260415130000|pmp-fhir-xK9mNqR7sLwJ4hYcB3n|MDM^T02|CTRL002|P|2.3
EVN|T02|20260415130000
PID|1|42|42||Smith^John^M||19850315|M|||123 Main St^^Anytown^NY^12345||5551234567|5559876543
PV1|1|O|||||1234567890^Jones^Sarah
TXA|1|LAB^Lab Report|AP|20260415|1234567890^Jones^Sarah|20260415||||||550e8400e29b41d4a716446655440000||||updated_report.pdf|AU
OBX|1|ED|DOC001^Document Content||updated_report.pdf^Application^PDF^Base64^JVBERi0xLjUK...
```

Note: Only the timestamp (MSH-7), control ID (MSH-10), filename (TXA-17), and OBX content differ. **TXA-12 is identical** — this is what tells eCW to overwrite.

---

## Files Reference

| File | Purpose |
|------|---------|
| `library/mdm_push_listener.php` | Event listeners for document create/replace |
| `library/hl7_template_engine.inc.php` | HL7 template placeholder resolution |
| `interface/orders/gen_hl7_mdm.inc.php` | MDM message generation orchestrator |
| `library/classes/Document.class.php` | Document model with `replaceContent()` method |
| `controllers/C_Document.class.php` | UI controller with Replace button |
| `sql/patch_mdm_push_migration.sql` | Database migration (tables + columns) |
| `sql/patch_hl7_templates.sql` | Default template seed script |
| `interface/orders/gen_hl7_order.inc.php` | MLLP/WHTTP transmission (`send_hl7_order()`) |

---

## Related Documentation

- [MDM^T02 Document Push (Original)](MDM_DOCUMENT_PUSH.md) — Initial upload flow implementation
- [OIE API Key Authentication](OIE_API_Key_Authentication.md) — API key setup for OIE channels
- [eCW HL7 Reports Inbound Specification (Aug 2022)](eCW_spec) — Official eCW MDM field requirements
