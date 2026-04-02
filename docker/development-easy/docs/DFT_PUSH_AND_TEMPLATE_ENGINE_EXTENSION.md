# DFT^P03 Billing Push & HL7 Template Engine Extension (All Message Types)

**Ticket:** ECH-245
**Branch:** `feature/hl7-template-engine-ecw-integration-echelon-245`

## Overview

This update adds two major capabilities:

1. **DFT^P03 Billing/Charges Push** — When billing charges are added via the Fee Sheet, OpenEMR generates a DFT^P03 HL7 message and transmits it via MLLP to a configured endpoint (OIE/Mirth Connect), which forwards it to downstream systems like eClinicalWorks (eCW).

2. **Template Engine Extension** — The configurable HL7 Template Engine (previously MDM-only) now supports **all four message types**: MDM^T02, ADT^A04, SIU^S12, and DFT^P03. Administrators can customize HL7 segments for any message type through the existing GUI at **Admin > System > HL7 Message Templates**.

---

## Why This Was Built

Previously, only MDM^T02 messages used the configurable template engine (GUI editor with placeholders). The ADT, SIU, and DFT generators used hardcoded segment building, meaning any field changes required code modifications. With all message types now template-driven:

- Administrators can add/remove fields and customize HL7 segments through the GUI
- No code changes needed when eCW or other receivers change field requirements
- Each message type has its own default template seeded via the migration script
- Backward compatibility is maintained — if no template exists, hardcoded generation is used as fallback

---

## Data Flow (DFT)

```
+--------------+    Event      +--------------+  gen_hl7_dft  +--------------+
|  OpenEMR UI  |-------------->|  DFT Push    |-------------->| send_hl7     |
|  (Fee Sheet  |  Dispatcher   |  Listener    |  DFT^P03      | _order()     |
|   Charges)   |               |              |               | (MLLP)       |
+--------------+               +--------------+               +------+-------+
                                                                      | MLLP
                                                                      v
+--------------+   MLLP/TCP   +--------------+   MLLP/TCP   +--------------+
|  eCW         |<-------------|     OIE      |<-------------|   OpenEMR    |
|  (Port 10009)|              |  CH-H DFT    |              |              |
|              |------------->|  (Port 6674) |              |              |
|  ACK         |              |              |              |              |
+--------------+              +--------------+              +--------------+
```

### Step-by-Step Flow (DFT)

1. **User adds billing charges** via the Fee Sheet on an encounter
2. `BillingUtilities::addBilling()` dispatches `BillingChargeCreatedEvent`
3. The **DFT push listener** (`dft_push_on_charge_created()`) catches the event
4. **Guard checks** run: Is DFT push enabled? Is a provider configured? Does the encounter have valid charges?
5. `gen_hl7_dft()` loads patient, encounter, provider, and billing data
6. **Template check**: loads template via `load_hl7_template('DFT^P03')` — if found, resolves placeholders; if not, falls back to hardcoded generation
7. `send_hl7_order()` transmits the message via **MLLP TCP** to the configured procedure provider endpoint

---

## Template Engine Extension — How It Works

### Before (MDM Only)

```
gen_hl7_mdm.inc.php  -->  load_mdm_template()  -->  build_mdm_placeholders()  -->  resolve_hl7_template()
gen_hl7_adt.inc.php  -->  [hardcoded segments only]
gen_hl7_siu.inc.php  -->  [hardcoded segments only]
gen_hl7_dft.inc.php  -->  [hardcoded segments only]
```

### After (All Message Types)

```
gen_hl7_mdm.inc.php  -->  load_hl7_template('MDM^T02')  -->  build_mdm_placeholders()  -->  resolve_hl7_template()
gen_hl7_adt.inc.php  -->  load_hl7_template('ADT^A04')  -->  build_adt_placeholders()  -->  resolve_hl7_template()
gen_hl7_siu.inc.php  -->  load_hl7_template('SIU^S12')  -->  build_siu_placeholders()  -->  resolve_hl7_template()
gen_hl7_dft.inc.php  -->  load_hl7_template('DFT^P03')  -->  build_dft_placeholders()  -->  resolve_hl7_template()
```

Each generator follows the same pattern:
1. Load data (patient, provider, encounter, etc.) — unchanged
2. Try to load a template from `hl7_message_templates` table
3. If template found: build placeholder map, resolve template, return
4. If no template: fall back to original hardcoded segment generation (backward compatible)

---

## Changes Made

### Modified Files (6 files)

#### 1. `library/hl7_template_engine.inc.php`

**New generic template loader** (replaces MDM-specific lookup):

| Function | Description |
|---|---|
| `load_hl7_template($message_type, $template_id)` | Loads template by message type (e.g., `'DFT^P03'`), with optional specific template ID override. Falls back to `is_default=1` for that type. |
| `load_mdm_template($template_id)` | Backward-compatible wrapper — calls `load_hl7_template('MDM^T02', ...)` |

**New placeholder builders**:

| Function | Description |
|---|---|
| `build_adt_placeholders($pdrow, $pprow, $event_type, $today)` | Patient + event placeholders for ADT messages |
| `build_siu_placeholders($row, $pprow, $event_type, $today)` | Patient + provider + appointment + facility placeholders for SIU messages |
| `build_dft_placeholders($pdrow, $pprow, $encrow, $urow, $charges, $today)` | Patient + provider + encounter + charge placeholders for DFT messages |
| `build_dft_ft1_segments($charges, $encounter_date, $urow)` | Builds all FT1 segment lines as a single `\r`-separated string (used by `{charge.ft1_segments}` placeholder) |

**Extended existing functions**:

| Function | What Was Added |
|---|---|
| `build_sample_placeholders()` | Sample values for `{event.type}`, `{appointment.*}`, `{encounter.*}`, `{facility.name}`, `{charge.ft1_segments}` |
| `get_placeholder_reference()` | New groups: Event Data, Appointment Data (SIU), Encounter Data (DFT), Charge Data (DFT), Facility Data |

#### 2. `interface/orders/gen_hl7_adt.inc.php`

- Added `require_once` for template engine
- Added template-based generation before hardcoded fallback: `load_hl7_template('ADT^' . $event_type)` -> `build_adt_placeholders()` -> `resolve_hl7_template()`
- Original hardcoded generation preserved as fallback

#### 3. `interface/orders/gen_hl7_siu.inc.php`

- Added `require_once` for template engine
- Added template-based generation in `gen_hl7_siu_from_data()`: `load_hl7_template('SIU^' . $event_type)` -> `build_siu_placeholders()` -> `resolve_hl7_template()`
- Original hardcoded generation preserved as fallback

#### 4. `interface/orders/gen_hl7_dft.inc.php`

- Added `require_once` for template engine
- Added template-based generation: `load_hl7_template('DFT^P03')` -> `build_dft_placeholders()` -> `resolve_hl7_template()`
- Original hardcoded generation preserved as fallback

#### 5. `library/globals.inc.php`

Added 3 new global settings in the Connectors section (after `dft_push_provider_id`):

| Setting | Type | Default | Description |
|---|---|---|---|
| `adt_push_template_id` | text | `''` | Template ID for ADT message generation |
| `siu_push_template_id` | text | `''` | Template ID for SIU message generation |
| `dft_push_template_id` | text | `''` | Template ID for DFT^P03 message generation |

These allow administrators to select a specific template by ID. When empty, the system uses the default template for each message type (where `is_default=1`).

#### 6. `contrib/ecw_categories_migration.php`

Added 3 new default template seeds (after existing MDM^T02 seed):

| Template | Message Type | Description |
|---|---|---|
| Default ADT^A04 (eCW-compatible) | `ADT^A04` | MSH, EVN, PID, PV1 with `{event.type}` for A04/A08/A11 |
| Default SIU^S12 (eCW-compatible) | `SIU^S12` | MSH, SCH, PID, PV1, AIG, AIL with appointment/provider placeholders |
| Default DFT^P03 (eCW-compatible) | `DFT^P03` | MSH, EVN, PID, PV1 with `{charge.ft1_segments}` for all FT1 lines |

All seeds are idempotent — safe to run multiple times.

---

## New Placeholders (Complete Reference)

### Event Data

| Placeholder | Description | Used By |
|---|---|---|
| `{event.type}` | Event type code (e.g., A04, S12, P03) | ADT, SIU, DFT |

### Appointment Data (SIU)

| Placeholder | Description |
|---|---|
| `{appointment.eid}` | Appointment event ID (pc_eid) |
| `{appointment.reason}` | Appointment reason text |
| `{appointment.category_id}` | Category ID |
| `{appointment.category_name}` | Category name (e.g., Office Visit) |
| `{appointment.duration}` | Duration in minutes |
| `{appointment.start_datetime}` | Start datetime (YYYYMMDDHHmmss) |
| `{appointment.end_datetime}` | End datetime (YYYYMMDDHHmmss) |
| `{appointment.status}` | Appointment status code |

### Encounter Data (DFT)

| Placeholder | Description |
|---|---|
| `{encounter.id}` | Encounter ID (visit number) |
| `{encounter.date}` | Encounter date (YYYYMMDD) |

### Charge Data (DFT)

| Placeholder | Description |
|---|---|
| `{charge.ft1_segments}` | All pre-built FT1 segment lines (one per charge, `\r`-separated). Same pattern as `{doc.obx_segment}` in MDM templates. |

### Facility Data

| Placeholder | Description |
|---|---|
| `{facility.name}` | Facility name |

### Existing Placeholders (unchanged)

All existing `{patient.*}`, `{provider.*}`, `{doc.*}`, `{pp.*}`, and `{sys.*}` placeholders continue to work as before.

---

## Default Templates

### ADT^A04 Template

```
MSH|^~\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.3
EVN|{event.type}|{sys.timestamp}
PID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}|||||{patient.ss}
PV1|1|O
```

Note: The `{event.type}` placeholder resolves to the actual event code (A04, A08, or A11), so one template can serve all ADT event types when used via the `adt_push_template_id` global setting.

### SIU^S12 Template

```
MSH|^~\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||SIU^{event.type}|{sys.msgid}|{pp.DorP}|2.3
SCH|{appointment.eid}||||||{appointment.reason}|{appointment.category_id}^{appointment.category_name}|{appointment.duration}^min|min|^^{appointment.duration}^{appointment.start_datetime}^{appointment.end_datetime}|{provider.npi}^{provider.lname}^{provider.fname}||||{provider.npi}^{provider.lname}^{provider.fname}|||||||||{appointment.status}
PID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}
PV1|1|O
AIG|1||{provider.npi}^{provider.lname}^{provider.fname}
AIL|1||{facility.name}
```

### DFT^P03 Template

```
MSH|^~\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||DFT^P03|{sys.msgid}|{pp.DorP}|2.3
EVN|P03|{sys.timestamp}
PID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}|||||{patient.ss}
PV1|1|O|||||{provider.npi}^{provider.lname}^{provider.fname}|||||||||||{encounter.id}
{charge.ft1_segments}
```

The `{charge.ft1_segments}` placeholder expands to one or more FT1 lines:

```
FT1|1|20260331|20260331|CG|99213^Office Visit Est||150.00|1|||||||||25|||1234567890^SMITH^JANE|||||Z00.00
FT1|2|20260331|20260331|CG|36415^Venipuncture||15.00|1|||||||||||||Z00.00
```

---

## DFT^P03 Message Structure

### MSH - Message Header
```
MSH|^~\&|<send_app>|<send_fac>|<recv_app>|<recv_fac>|<timestamp>||DFT^P03|<ctrl_id>|P|2.3
```

### EVN - Event Type
```
EVN|P03|<timestamp>
```

### PID - Patient Identification
```
PID|1|<pid>|<pid>||<lname>^<fname>^<mname>||<DOB>|<sex>|||<street>^^<city>^<state>^<zip>||<phone_home>|<phone_biz>|||||<SSN>
```

### PV1 - Patient Visit
```
PV1|1|O|||||<npi>^<provider_lname>^<provider_fname>|||||||||||<encounter_id>
```

### FT1 - Financial Transaction (one per charge line)

| Position | Field Name | Value |
|---|---|---|
| FT1-1 | Set ID | Sequential (1, 2, 3...) |
| FT1-2 | Transaction Date | Encounter service date (YYYYMMDD) |
| FT1-3 | Transaction Posting Date | Billing row date |
| FT1-4 | Transaction Type | `CG` (Charge) |
| FT1-5 | Transaction Code | `<CPT code>^<description>` |
| FT1-7 | Transaction Amount | Fee amount (e.g., `150.00`) |
| FT1-8 | Transaction Quantity | Units |
| FT1-16 | Procedure Code Modifier | Modifier code |
| FT1-20 | Performed By Code | `<npi>^<lname>^<fname>` |
| FT1-25 | Diagnosis Code | ICD codes (e.g., `Z00.00^J06.9`) |

---

## Files Not Changed

These files required **no modifications** because they are already generic:

| File | Why No Changes |
|---|---|
| `interface/super/edit_hl7_templates.php` | Template selector already shows all message types from DB. `message_type` field is editable. |
| `interface/super/edit_hl7_templates_ajax.php` | Preview already uses `build_sample_placeholders()` which we extended. Works automatically. |
| `sql/patch_hl7_templates.sql` | Kept as-is (MDM seed only). New seeds go through migration script. |

---

## Configuration

### Global Settings

Go to **Administration > Globals > Connectors**:

| Setting | Value | Description |
|---|---|---|
| Enable DFT^P03 Billing Push | **Checked** | Master toggle for DFT push |
| DFT Push Procedure Provider ID | ppid (e.g., `5`) | Endpoint for DFT MLLP |
| ADT Push Message Template ID | (optional) | Specific template ID for ADT |
| SIU Push Message Template ID | (optional) | Specific template ID for SIU |
| DFT Push Message Template ID | (optional) | Specific template ID for DFT |

Template ID settings are optional. When left empty, the system uses the default template for each message type (the one with `is_default=1` in the `hl7_message_templates` table).

### Template Editor

**Admin > System > HL7 Message Templates**

After running the migration, the template dropdown shows all 4 message types:
- MDM^T02
- ADT^A04
- SIU^S12
- DFT^P03

The placeholder sidebar auto-populates with all available placeholders (including the new ones). Click any placeholder to insert it into the template at the cursor position.

---

## Deployment

After deploying the code, run the migration script to seed the new templates:

```bash
docker exec <openemr-container> php /var/www/localhost/htdocs/openemr/contrib/ecw_categories_migration.php
```

This single command handles everything:
1. Creates eCW document categories with report codes (if not already present)
2. Creates the `hl7_message_templates` table (if not already present)
3. Seeds default MDM^T02 template (if not already present)
4. **Seeds default ADT^A04 template** (new)
5. **Seeds default SIU^S12 template** (new)
6. **Seeds default DFT^P03 template** (new)

The script is idempotent — safe to run multiple times. Existing templates are never overwritten.

---

## Customization Examples

### Remove SSN from ADT messages

Edit the ADT^A04 template and remove `|{patient.ss}` from the PID segment:

```
PID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}
```

### Add NTE segment to DFT for billing notes

Edit the DFT^P03 template and add a line before `{charge.ft1_segments}`:

```
...
PV1|1|O|||||{provider.npi}^{provider.lname}^{provider.fname}|||||||||||{encounter.id}
NTE|1||Charges for encounter {encounter.id} on {encounter.date}
{charge.ft1_segments}
```

### Remove AIG/AIL from SIU messages

If eCW doesn't need provider/location resource segments, just delete those lines from the SIU^S12 template.

### Use one template for all ADT event types

Set `adt_push_template_id` in Globals to the ID of the ADT^A04 template. The `{event.type}` placeholder will resolve to the actual event code (A04, A08, or A11) regardless of which template is loaded.

---

## Backward Compatibility

All changes are backward compatible:

| Scenario | Behavior |
|---|---|
| Migration not run (no templates in DB) | All generators use hardcoded fallback — identical output to before |
| Template exists but is deactivated (`active=0`) | Falls back to hardcoded generation |
| `load_mdm_template()` called by existing MDM code | Wrapper calls `load_hl7_template('MDM^T02')` — same behavior |
| Template ID global is empty | Uses default template for that message type (`is_default=1`) |
| Template ID global is set to invalid ID | Falls back to default template, then to hardcoded |

---

## Verification Checklist

| # | Test | Expected Result |
|---|---|---|
| 1 | Run migration script | 3 new templates seeded (ADT, SIU, DFT) |
| 2 | Open Admin > System > HL7 Message Templates | All 4 templates appear in dropdown |
| 3 | Select DFT^P03 template | FT1 placeholder visible in sidebar, template body shows `{charge.ft1_segments}` |
| 4 | Click Preview on each template | Sample data resolves correctly for all placeholders |
| 5 | Edit DFT template (e.g., remove PV1) and save | Template saves without error |
| 6 | Trigger Fee Sheet charge | DFT message reflects template changes |
| 7 | Delete all templates from DB | ADT/SIU/DFT push still works (hardcoded fallback) |
| 8 | Create patient with ADT push enabled | ADT^A04 uses template if available, otherwise hardcoded |
| 9 | Create appointment with SIU push enabled | SIU^S12 uses template if available, otherwise hardcoded |
