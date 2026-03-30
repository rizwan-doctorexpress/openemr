# HL7 Message Template Engine & eCW MDM Integration

**Ticket:** ECH-245
**Branch:** `feature/hl7-template-engine-ecw-integration-echelon-245`

## Overview

This feature introduces a configurable HL7 Message Template Engine for OpenEMR and updates the MDM^T02 document push to comply with eClinicalWorks (eCW) Report Results Integration requirements. Instead of hardcoded HL7 message segments, administrators can now define and edit message templates through a GUI, using placeholders for dynamic data.

## Why This Was Built

The eCW integration team provided a scope document ("Report Results Integration Uni-Directional Scope") specifying exact field requirements for MDM^T02 messages. Several fields were missing or formatted incorrectly in the original implementation:

1. **TXA-2 (Report Code)** — eCW requires a Report Code + Report Name (e.g., `POA^Power of Attorney`), but we were only sending the category name
2. **TXA-6 (Report/Result Date)** — Required by eCW but was empty in our messages
3. **TXA-5 (Provider ID/Name)** — Must match providers mapped in eCW's system
4. **TXA-16 (Document Filename)** — eCW requires a filename for the uploaded document; was empty and caused "Fail to upload file. Filename is empty." error
5. **OBX.5.1 (Filename in ED segment)** — eCW reads the document filename from the first subcomponent of OBX.5; was missing, causing "Filename is empty" even after TXA-16 was populated
6. **Document Categories** — eCW provided a compendium of 28 document folder names with report codes that must match

Rather than hardcoding these fixes for eCW alone, we built a template engine so future integrations with other systems won't require code changes.

## Changes Made

### New Files

| File | Description |
|---|---|
| `library/hl7_template_engine.inc.php` | Core template engine — placeholder map builder, resolver, sample data generator, and placeholder reference |
| `interface/super/edit_hl7_templates.php` | Admin GUI page — template editor with textarea, placeholder sidebar (click-to-insert), and live preview |
| `interface/super/edit_hl7_templates_ajax.php` | AJAX handler for template preview |
| `sql/patch_hl7_templates.sql` | Database migration — creates `hl7_message_templates` table and seeds default template |
| `contrib/ecw_categories_migration.php` | Automated migration script for eCW categories, report codes, and template table setup |
| `docker/development-easy/docs/HL7_TEMPLATE_ENGINE_ECW_INTEGRATION.md` | This documentation |

### Modified Files

| File | Change |
|---|---|
| `interface/orders/gen_hl7_mdm.inc.php` | Refactored from ~240 lines of hardcoded segments to ~100 lines using the template engine. Loads template from DB, builds placeholder map, resolves template. |
| `library/globals.inc.php` | Added `mdm_push_txa2_override` (TXA-2 override setting), `mdm_push_template_id` (template selection setting) |
| `interface/main/tabs/menu/menus/standard.json` | Added "HL7 Message Templates" menu entry under Admin > System |

### ADT/SIU Push (included from prior work)

| File | Description |
|---|---|
| `interface/orders/gen_hl7_adt.inc.php` | ADT^A04/A08 message generator for patient demographics push |
| `interface/orders/gen_hl7_siu.inc.php` | SIU^S12/S13/S15 message generator for appointment push |
| `library/adt_push_listener.php` | Patient create/update event listener |
| `library/siu_push_listener.php` | Appointment create/update/delete event listener |
| `src/Events/Appointments/` | Appointment event classes (Created, Updated, Deleted) |
| `docker/development-easy/docs/ADT_SIU_PUSH.md` | ADT/SIU documentation |

## HL7 Template Engine

### How It Works

1. Templates are stored in the `hl7_message_templates` database table
2. Each template contains HL7 segment structure with `{placeholder}` tokens
3. When an MDM^T02 message is generated, the engine:
   - Loads the active template from the database
   - Builds a placeholder map from patient, document, provider, and system data
   - Resolves all placeholders via `str_replace()`
   - Returns the complete HL7 message

### Available Placeholders

**Patient Data** (`patient.*`):
- `{patient.pid}`, `{patient.pubpid}`, `{patient.fname}`, `{patient.lname}`, `{patient.mname}`
- `{patient.dob}`, `{patient.sex}`, `{patient.street}`, `{patient.city}`, `{patient.state}`, `{patient.zip}`
- `{patient.phone_home}`, `{patient.phone_biz}`, `{patient.ss}`

**Provider Data** (`provider.*`):
- `{provider.npi}`, `{provider.fname}`, `{provider.lname}`

**Document Data** (`doc.*`):
- `{doc.id}`, `{doc.uuid}`, `{doc.unique_id}`, `{doc.date}`, `{doc.mimetype}`
- `{doc.category_name}`, `{doc.category_code}`, `{doc.filename}`
- `{doc.obx_segment}` — Special placeholder that generates the entire OBX segment with document content

| Placeholder | Description |
|---|---|
| `{doc.filename}` | Original document filename (e.g., `report.pdf`). Used in **TXA-16** (Unique Document File Name). Falls back to `DOC-<id>.<ext>` if no filename is stored. **Required by eCW** — without it, eCW returns "Fail to upload file. Filename is empty." |

**Endpoint** (`pp.*`):
- `{pp.send_app_id}`, `{pp.send_fac_id}`, `{pp.recv_app_id}`, `{pp.recv_fac_id}`, `{pp.DorP}`

**System** (`sys.*`):
- `{sys.timestamp}`, `{sys.msgid}`, `{sys.date}`

### Default Template (eCW-compatible)

```
MSH|^~\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||MDM^T02|{sys.msgid}|{pp.DorP}|2.3
EVN|T02|{sys.timestamp}
PID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}
PV1|1|O|||||{provider.npi}^{provider.lname}^{provider.fname}
TXA|1|{doc.category_code}^{doc.category_name}|AP|{doc.date}|{provider.npi}^{provider.lname}^{provider.fname}|{doc.date}||||||{doc.unique_id}||||{doc.filename}|AU
{doc.obx_segment}
```

### TXA Segment Field Map

| Position | Field Name | Placeholder | Notes |
|---|---|---|---|
| TXA-1 | Set ID | `1` (hardcoded) | Always 1 |
| TXA-2 | Document Type | `{doc.category_code}^{doc.category_name}` | Report Code + Name from category |
| TXA-3 | Document Content Presentation | `AP` | Always AP |
| TXA-4 | Activity Date/Time | `{doc.date}` | Document upload timestamp |
| TXA-5 | Primary Activity Provider | `{provider.npi}^{provider.lname}^{provider.fname}` | Must be mapped in eCW |
| TXA-6 | Origination Date/Time | `{doc.date}` | Report/Result date — required by eCW |
| TXA-7 to TXA-11 | (unused) | empty | |
| TXA-12 | Unique Document Number | `{doc.unique_id}` | Document UUID |
| TXA-13 to TXA-15 | (unused) | empty | |
| TXA-16 | Unique Document File Name | `{doc.filename}` | **Required by eCW** — original filename of the uploaded document |
| TXA-17 | Document Completion Status | `AU` | Authenticated |

### OBX Segment Structure (Encapsulated Data)

The `{doc.obx_segment}` placeholder generates the full OBX segment for binary documents (PDF, images, etc.) using the HL7 **ED (Encapsulated Data)** type.

**Format:**
```
OBX|1|ED|DOC001^Document Content||<filename>^Application^<subtype>^Base64^<base64data>
```

**OBX.5 Subcomponents (ED data type):**

| Position | Field | Value | Notes |
|---|---|---|---|
| OBX.5.1 | Source Application / Filename | `report.pdf` | **Required by eCW** — document filename. eCW reads this field to determine the uploaded file's name. Without it, eCW returns "Fail to upload file. Filename is empty." |
| OBX.5.2 | Type of Data | `Application` | MIME type category |
| OBX.5.3 | Data Subtype | `PDF`, `JPEG`, `PNG`, `TIFF`, `RTF` | Auto-detected from document MIME type |
| OBX.5.4 | Encoding | `Base64` | Always Base64 for binary documents |
| OBX.5.5 | Data | `<base64 content>` | Base64-encoded document content |

**Example resolved OBX segment:**
```
OBX|1|ED|DOC001^Document Content||patient_report.pdf^Application^PDF^Base64^JVBERi0xLjQKMS...
```

For text documents (`text/*` MIME type), the OBX uses the **TX** data type instead of ED:
```
OBX|1|TX|DOC001^Document Content||<text content>
```

### Customization Examples

**Remove report code from TXA-2** (send name only):
```
TXA|1|{doc.category_name}|AP|...
```

**Use public patient ID instead of internal**:
```
PID|1|{patient.pubpid}|{patient.pubpid}||...
```

**Remove EVN segment entirely**: Just delete the EVN line from the template.

## eCW Document Categories & Report Codes

28 eCW document category folders were added with their corresponding report codes:

| Code | Category Name |
|---|---|
| POA | Power of Attorney |
| PID | Patient Information Documents |
| EAF | Employer Authorisation Forms |
| MCF | Medical Cannabis Forms |
| CF | Consent Forms |
| MRF | Medical Release Forms |
| I&IC | ID and Insurance Card |
| AF | Accident Forms |
| WP | Work Permit |
| E | ECG |
| XR | X-Ray Reports |
| RIN | Referrals In |
| ROUT | Referrals Out |
| LR | Lab Results |
| CD | Chart Documents |
| CN | Consult Notes |
| LID | Life Insurance Docs |
| IF | Immunization Forms |
| PD | Procedure Documents |
| UR | Ultrasound Reports |
| CDP | Controlled Drug PIL |
| M | Misc. |
| DD | Dermatology Drawing |
| KF | KAP Forms |
| PSYCH | Psych Notes |
| RF | Requisition Forms |
| C | Correspondence |

Report codes are stored in the `codes` column of the `categories` table.

## eCW Matching Criteria

Per the eCW scope document:

**Patient Matching:** Last Name (PID.5.0) + First Name (PID.5.1) + Date of Birth (PID.7)

**Report Results Matching:** Unique Document ID (TXA.12) + Report Code (TXA.2)

## Required eCW Fields Checklist

All 12 fields required by eCW are present in the default template:

| # | Field | Segment | Status |
|---|---|---|---|
| 1 | Patient Name | PID.5 | Sent |
| 2 | Date of Birth | PID.7 | Sent |
| 3 | Unique Document ID | TXA.12 | Sent (UUID) |
| 4 | Licensed Provider ID & Name | TXA.5 | Sent (NPI^LastName^FirstName) |
| 5 | Report Code & Name | TXA.2 | Sent (Code^Name from category) |
| 6 | Report/Result Date | TXA.6 | Sent (document date) |
| 7 | Unique Message ID | MSH.10 | Sent |
| 8 | Facility ID | MSH.5 | Sent (from procedure provider config) |
| 9 | Embedded PDF | OBX.5.5 | Sent (Base64-encoded content) |
| 10 | ED Identifier | OBX.2 | Sent |
| 11 | Document Filename (TXA) | TXA.16 | Sent (original filename or fallback `DOC-<id>.pdf`) |
| 12 | Document Filename (OBX) | OBX.5.1 | Sent (original filename in ED first subcomponent — **required by eCW**) |

## Issues Encountered & Fixes

| Issue | Root Cause | Fix |
|---|---|---|
| eCW "Fail to upload file. Filename is empty." (OBX) | OBX.5 ED data type was missing the filename in subcomponent 1. Format was `Application^PDF^Base64^<data>` instead of `<filename>^Application^PDF^Base64^<data>` | Added `$doc->get_name()` as OBX.5.1 (first subcomponent) in `build_mdm_obx_segment()`. eCW reads the filename from this position. |
| eCW "Filename is empty." (TXA-16) | TXA-16 (Unique Document File Name) was empty in the template | Added `{doc.filename}` placeholder resolved from `$doc->get_name()` with fallback to `DOC-<id>.<ext>`. Updated default template to include it in TXA-16. |
| TXA-2 missing Report Code | Only category name was sent, not the code | Added `{doc.category_code}` and stored eCW report codes in `categories.codes` column |
| TXA-6 empty | Report/Result Date was not being populated | Added `{doc.date}` to TXA-6 position using `hl7Time($doc->get_date())` |
| hl7Text() escapes `^` character | Passing `Code^Name` through `hl7Text()` escaped the caret to `\S\` | Output code and name as separate components with literal `^` in template |
| Provider mismatch | Provider NPI/Name in message must match eCW's Doctor Codes mapping | Coordinated with eCW team to add provider to their MAPPINGS > DOCTOR CODES |

## Deployment

After deploying the code, run the migration script:

```bash
docker exec <openemr-container> php /var/www/localhost/htdocs/openemr/contrib/ecw_categories_migration.php
```

This single command:
1. Creates all 28 eCW document categories with report codes
2. Creates the `hl7_message_templates` table
3. Seeds the default MDM^T02 template

### Updating Existing Templates

If the migration was already run with an older template (missing `{doc.filename}` in TXA-16), run this SQL to update:

```sql
UPDATE hl7_message_templates
SET template_body = REPLACE(template_body, '{doc.unique_id}|||||AU', '{doc.unique_id}||||{doc.filename}|AU')
WHERE message_type = 'MDM^T02';
```

Or update via the Admin GUI at **Admin > System > HL7 Message Templates**.

## Admin GUI Access

**Template Editor:** Admin > System > HL7 Message Templates

**Global Settings:** Admin > Globals > Connectors
- MDM Push TXA-2 Document Type Override
- MDM Push Message Template ID

## Configuration for eCW

1. Ensure the procedure provider has correct MSH fields (Sending/Receiving App and Facility IDs)
2. Ensure the uploading user has a valid NPI number and is mapped in eCW's **MAPPINGS > DOCTOR CODES**
3. Upload documents to eCW-matching category names (with report codes in the `codes` column)
4. Coordinate with eCW team to map provider NPIs and report codes in their compendium
5. Verify the template includes `{doc.filename}` in TXA-16 — eCW rejects messages without a filename
6. The OBX segment automatically includes the filename in OBX.5.1 — this is handled in code by `build_mdm_obx_segment()`, not in the template
