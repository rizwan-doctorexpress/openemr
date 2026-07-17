# HL7 Integration Features Documentation

This document covers all HL7/Echelon/eCW integration features added to OpenEMR, including the Interface Status Dashboard, the Interfaces globals tab, the Partner Activity Report, and the Patient eCW Linked badges.

---

## 1. HL7 Interface Status Dashboard

### Overview

The HL7 Interface Status Dashboard provides operational visibility into all HL7 interfaces in the OpenEMR instance. It is accessible via **Admin > System > HL7 Interface Status** and requires the `admin > super` ACL.

The dashboard monitors both outbound push interfaces (ADT, SIU, DFT, MDM, PN) and the inbound MLLP listener, displaying real-time status, message counts, and a filterable activity log.

### Interface Overview Cards (Top Row)

Six cards show the current state of each interface:

| Card | Global Setting | Provider Setting |
|------|---------------|-----------------|
| ADT | `adt_push_enabled` | `adt_push_provider_id` |
| SIU | `siu_push_enabled` | `siu_push_provider_id` |
| DFT | `dft_push_enabled` | `dft_push_provider_id` |
| MDM | `mdm_push_enabled` | `mdm_push_provider_id` |
| PN | `pn_push_enabled` | `pn_push_provider_id` |
| MLLP Listener | `mllp_listener_enabled` | `mllp_listener_port` |

**Status dot colors:**
- **Green**: Interface is enabled and has activity within the last 24 hours
- **Amber**: Interface is enabled but no activity in the last 24 hours
- **Red**: Interface is disabled
- **Gray**: Interface is not configured (no procedure provider ID set)

Each card displays:
- Interface name and direction (Inbound/Outbound)
- Enabled/Disabled/Not Configured badge
- Endpoint address (host:port from `procedure_providers`, or listener port for MLLP)
- Time since last activity

### Message Counters (Middle Row)

Two tables showing message counts aggregated by interface type:
- **Today**: Counts since midnight
- **Last 7 Days**: Counts for the past week

Columns: Type, Inbound, Outbound, Errors, Total

### Recent Activity Log (Bottom)

A DataTable showing the last 200 HL7 log entries with:
- **Timestamp**: When the event occurred
- **Direction**: OUT (blue), IN (green), or SYS (gray) badge
- **Type**: Interface type (ADT, SIU, DFT, MDM, PN, HL7, SYS)
- **User**: The user who triggered the event (or "system" for inbound/listener)
- **Status**: Success (green check) or failure (red X)
- **Details**: Decoded log comment with message specifics

**Filters:**
- Type dropdown (ADT, SIU, DFT, MDM, PN, HL7, SYS)
- Direction dropdown (Outbound, Inbound, System)
- Date range (start and end date)
- Filter and Reset buttons

**Auto-refresh**: Enabled by default, refreshes all dashboard data every 30 seconds. Can be toggled via checkbox.

### Event Types Tracked

| Event | Interface | Direction | Source |
|-------|-----------|-----------|--------|
| `adt_patient_push` | ADT | Outbound | `library/adt_push_listener.php` |
| `siu_appt_push` | SIU | Outbound | `library/siu_push_listener.php` |
| `dft_charge_push` | DFT | Outbound | `library/dft_push_listener.php` |
| `mdm_doc_push` | MDM | Outbound | `library/mdm_push_listener.php` |
| `pn_push` | PN | Outbound | `library/pn_push_listener.php` |
| `mllp_receive` | HL7 | Inbound | `library/mllp_listener.php` |
| `mllp_adt_receive` | ADT | Inbound | `library/mllp_inbound_handlers.inc.php` |
| `mllp_siu_receive` | SIU | Inbound | `library/mllp_inbound_handlers.inc.php` |
| `mllp_dft_receive` | DFT | Inbound | `library/mllp_inbound_handlers.inc.php` |
| `mllp_listener` | SYS | System | `library/mllp_listener.php` |

Note: `proc_order_xmit` events are excluded from the dashboard because they duplicate every successful outbound push and would double-count messages.

### Dashboard Files

| File | Purpose |
|------|---------|
| `interface/super/hl7_interface_status.php` | Main dashboard page |
| `interface/super/hl7_interface_status_ajax.php` | AJAX data endpoint |
| `interface/main/tabs/menu/menus/standard.json` | Menu entry (Admin > System > HL7 Interface Status) |

---

## 2. Interfaces Tab (Admin > Globals > Interfaces)

### Overview

All HL7/Echelon integration settings live in a dedicated **Interfaces** tab in Admin > Globals. This separates HL7 configuration from the Documents tab where it was previously mixed in with document storage settings.

### Why a Separate Tab

Previously, 20+ HL7 settings were a flat list in the Documents tab with no grouping. Admins had to scroll through unrelated document settings to find HL7 configuration. The Interfaces tab provides:
- A dedicated location for all HL7 settings
- Visual sub-header dividers grouping settings by interface type
- Test Connection buttons for verifying endpoint reachability
- Edit Provider links for quick access to the procedure provider editor

### Sub-Header Groups

Settings are organized into 7 visual groups with blue header dividers:

| Sub-Header | Settings |
|------------|----------|
| **MDM -- Document Push** | `mdm_push_enabled`, `mdm_push_provider_id`, `mdm_push_category_ids`, `mdm_push_txa2_override`, `mdm_push_template_id`, `mdm_push_template_id_t10` |
| **Progress Notes -- ORU Push** | `pn_push_enabled`, `pn_push_provider_id` |
| **ADT -- Patient Push** | `adt_push_enabled`, `adt_push_provider_id` |
| **SIU -- Appointment Push** | `siu_push_enabled`, `siu_push_provider_id` |
| **DFT -- Billing Push** | `dft_push_enabled`, `dft_push_provider_id` |
| **HL7 Message Templates** | `adt_push_template_id`, `siu_push_template_id`, `dft_push_template_id` |
| **MLLP -- Inbound Listener** | `mllp_listener_enabled`, `mllp_listener_port`, `mllp_listener_allowed_ips` |

Sub-headers are implemented as `html_display_section` entries in `library/globals.inc.php` using `GlobalSetting::DATA_TYPE_HTML_DISPLAY_SECTION` with a `render_callback` closure.

### Test Connection Buttons

Each push provider ID field (MDM, PN, ADT, SIU, DFT) has a companion action row below it containing:

- **Test Connection** button: Sends an AJAX POST to `interface/super/hl7_interface_test_ajax.php` with the procedure provider ID. The endpoint:
  1. Looks up the `remote_host` from the `procedure_providers` table for that ppid
  2. Parses the host:port format
  3. Attempts a TCP socket connection using `stream_socket_client()` with a 5-second timeout
  4. Returns JSON success/failure — no HL7 data is sent, only tests TCP reachability
  - **Success**: Green check icon with "Connected to host:port"
  - **Failure**: Red X icon with error details (e.g., "Connection refused")
- **Edit Provider** link: Opens `interface/orders/procedure_provider_edit.php?ppid=N` in a new tab for quick access to edit the endpoint host:port
- **No provider configured**: If the provider ID field is empty, a muted message appears: "Set a Provider ID above to enable connection testing"

The JavaScript for the Test Connection buttons is injected via a final `html_display_section` entry (`hl7_section_js`) that renders an inline `<script>` block using jQuery event delegation on `.hl7-test-conn` buttons.

### Technical Implementation

- Sub-headers and action rows use `GlobalSetting::DATA_TYPE_HTML_DISPLAY_SECTION` with `GlobalSetting::DATA_TYPE_OPTION_RENDER_CALLBACK` closures in the 5th array element of each globals entry
- The AJAX endpoint requires `admin > super` ACL and CSRF token validation
- The test connection endpoint does NOT send any HL7 data — it only verifies the TCP port is reachable
- No data is written to the database by any of these features

### Interfaces Tab Files

| File | Purpose |
|------|---------|
| `library/globals.inc.php` | Interfaces tab definition with sub-headers, action rows, and inline JS |
| `interface/super/hl7_interface_test_ajax.php` | AJAX endpoint for TCP connection testing |

---

## 3. Partner Activity Report

### Overview

The Partner Activity Report provides admin visibility into which external partners have data in the OpenEMR instance and how much. This is essential for multi-partner tenancy (Echelon) where multiple eCW practices or external systems share the same OpenEMR database, and documents/appointments are tagged with `partner_id` and `case_id` for isolation.

### Why This Report Exists

The `partner_id` column on `documents` and `case_id` column on both `documents` and `openemr_postcalendar_events` were added for multi-partner data isolation, but there was no admin UI to see:
- How many partners are active in the system
- Which case IDs exist and how much data each has
- When was the first and last activity for each partner
- Whether a partner that should be sending data is actually sending it

Without this report, the only way to check would be raw SQL queries against the database.

### Access

**Reports > Clinic > Partner Activity** (requires `admin > super` ACL).

### What It Shows

**Documents by Partner** table:
- **Partner ID**: The `partner_id` value from the `documents` table (or "(none)" for locally-created documents)
- **Case ID**: The `case_id` value from the `documents` table (or "(none)" if not tagged)
- **Document Count**: Number of non-deleted documents matching that partner/case combination
- **Earliest**: Date of the oldest document in that group
- **Latest**: Date of the newest document in that group
- **Total row**: Sum of all document counts

**Appointments by Case** table:
- **Case ID**: The `case_id` value from `openemr_postcalendar_events` (or "(none)" if not tagged)
- **Appointment Count**: Number of appointments matching that case
- **Earliest**: Earliest appointment date in that group
- **Latest**: Latest appointment date in that group
- **Total row**: Sum of all appointment counts

Both tables support DataTables sorting, search, and pagination (25 rows per page).

### Date Range Filter

An optional From/To date range filter at the top restricts:
- Document results by `documents.date`
- Appointment results by `openemr_postcalendar_events.pc_eventDate`

### Migration Column Detection

The report gracefully handles databases where the `partner_id`/`case_id` migration has not been applied yet:
- Uses `SHOW COLUMNS` to detect whether `documents.partner_id`, `documents.case_id`, and `openemr_postcalendar_events.case_id` exist before running queries
- If columns are missing, shows a **yellow warning banner** listing the missing columns and directing the admin to run the database upgrade (Administration > System > Patch Database)
- Tables for missing columns show a muted message instead of crashing with an SQL error

The migration that adds these columns is in `sql/7_0_2-to-7_0_3_upgrade.sql`:
```sql
ALTER TABLE documents ADD COLUMN partner_id VARCHAR(255) DEFAULT NULL;
ALTER TABLE documents ADD COLUMN case_id VARCHAR(255) DEFAULT NULL;
ALTER TABLE openemr_postcalendar_events ADD COLUMN case_id VARCHAR(255) DEFAULT NULL;
```

### SQL Sources

Documents query:
```sql
SELECT
    COALESCE(NULLIF(d.partner_id, ''), '(none)') as partner_id,
    COALESCE(NULLIF(d.case_id, ''), '(none)') as case_id,
    COUNT(*) as doc_count,
    MIN(d.date) as earliest,
    MAX(d.date) as latest
FROM documents d
WHERE d.deleted = 0
GROUP BY d.partner_id, d.case_id
ORDER BY d.partner_id, d.case_id
```

Appointments query:
```sql
SELECT
    COALESCE(NULLIF(e.case_id, ''), '(none)') as case_id,
    COUNT(*) as appt_count,
    MIN(e.pc_eventDate) as earliest,
    MAX(e.pc_eventDate) as latest
FROM openemr_postcalendar_events e
WHERE e.pc_eventstatus != 0
GROUP BY e.case_id
ORDER BY e.case_id
```

### Database Impact

**None.** The report is entirely read-only. No new tables, no new columns, no new rows are created. It only runs SELECT queries against existing data.

### Partner Activity Report Files

| File | Purpose |
|------|---------|
| `interface/reports/partner_activity_report.php` | Report page |
| `interface/main/tabs/menu/menus/standard.json` | Menu entry (Reports > Clinic > Partner Activity) |

---

## 4. Patient eCW Linked Badge

### Overview

When viewing a patient's demographics dashboard, clinicians can see at a glance whether that patient's data has been synced via HL7 interfaces. An "eCW Linked" badge appears below the "Medical Record Dashboard" heading when HL7 sync activity is detected for that patient.

### Why This Exists

When a patient is synced between OpenEMR and eCW (or another external system) via ADT/SIU messages, clinicians had no way to know this from the patient chart. They couldn't tell if a patient was part of the HL7 integration or only exists locally. The badge provides immediate visual confirmation of HL7 sync status.

### Where It Appears

**Patient > Dashboard** (`interface/patient_file/summary/demographics.php`), immediately after the "Medical Record Dashboard - [Patient Name]" heading and before the horizontal navigation menu (Dashboard | History | Report | Documents...).

### Badge Display

When a patient has HL7 activity:
- **`[eCW Linked]`** — Blue info badge indicating this patient has HL7 sync activity
- **`[ADT ↑]`** — ADT message was pushed outbound (arrow-up = sent to external system)
- **`[ADT ↓]`** — ADT message was received inbound (arrow-down = received from external system)
- **`[SIU ↑]`** — SIU appointment message was pushed outbound
- **`[SIU ↓]`** — SIU appointment message was received inbound

Example display: `[eCW Linked] [ADT ↑] [SIU ↑]` for a patient synced outbound via both ADT and SIU.

When a patient has **no** HL7 activity: **Nothing is shown** — no badge, no placeholder, no extra space.

### Conditions for Badge to Appear

All of these must be true:
1. At least one push interface must be **enabled** in globals (`adt_push_enabled` or `siu_push_enabled` must be set to `1` in Admin > Globals > Interfaces)
2. There must be at least one matching **log entry** in the `log` table for that patient's PID
3. The log comment must contain the patient's PID in the expected format (see below)

If none of these conditions are met, no badge appears.

### How It Works (Technical)

The badge queries the OpenEMR `log` table. Log comments are **base64-encoded** by `EventAuditLogger` before storage, so the queries use MySQL's `FROM_BASE64()` function to decode before matching:

| Check | Log Event | Decoded Comment Pattern | Example Match |
|-------|-----------|------------------------|---------------|
| ADT sent | `adt_patient_push` | `%Patient PID: {pid}%` | "ADT^A08 sent - Patient PID: 1, Provider: 2" |
| ADT received | `mllp_adt_receive` | `%PID: {pid}%` | "ADT^A08 received - Updated patient PID: 1 (Khan, Abraham)" |
| SIU sent | `siu_appt_push` | `%Patient: {pid}%` | "SIU^S12 sent - Appointment EID: 43, Patient: 29, Provider: 11" |
| SIU received | `mllp_siu_receive` | `%patient={pid}%` | "SIU^S12 received - Created appointment pc_eid=35, patient=1" |

Each query:
```sql
SELECT id FROM log
WHERE event = '{event_name}'
AND CAST(FROM_BASE64(comments) AS CHAR) LIKE '{pattern}'
LIMIT 1
```

- Uses `LIMIT 1` — only checks for existence, does not count
- The `event` column is indexed, so the query first narrows to a small subset before decoding comments
- Only runs when loading a single patient's demographics page, not in bulk

### Why FROM_BASE64 is Needed

OpenEMR's `EventAuditLogger` (at `src/Common/Logging/EventAuditLogger.php:770`) base64-encodes all log comments before storing them in the database. This means a comment like `"ADT^A08 sent - Patient PID: 1"` is stored as `"QURUXEEwOCBzZW50IC0gUGF0aWVudCBQSUQ6IDE="`. A plain `LIKE '%Patient PID: 1%'` would search the base64 text and never match. `FROM_BASE64()` decodes the stored value back to plaintext before the LIKE comparison.

### Database Impact

**None.** The badge is entirely read-only. It runs SELECT queries against the existing `log` table. No new data is written.

### Patient Badge Files

| File | Purpose |
|------|---------|
| `interface/patient_file/summary/demographics.php` | Badge rendering logic (PHP + HTML) |

---

## 5. Configuration Prerequisites (All Features)

1. **Global Settings** (Admin > Globals > Interfaces):
   - Enable the desired push interfaces (`adt_push_enabled`, `siu_push_enabled`, etc.)
   - Set the procedure provider ID for each interface (`adt_push_provider_id`, etc.)
   - Optionally set message template IDs (`adt_push_template_id`, etc.)
   - Enable and configure the MLLP listener if receiving inbound messages

2. **Procedure Providers** (Procedures > Providers):
   - Configure the MLLP endpoint (host:port) in the `remote_host` field for each outbound push interface
   - The Test Connection buttons and HL7 Interface Status Dashboard both read `remote_host` from the `procedure_providers` table

3. **Database Migration** (for Partner Activity Report):
   - The `partner_id` and `case_id` columns must exist — run the database upgrade if migrating from an older version

4. **ACL Requirements**:
   - HL7 Interface Status Dashboard: `admin > super`
   - Interfaces globals tab: `admin > super`
   - Partner Activity Report: `admin > super`
   - Patient eCW Linked Badge: visible to anyone who can view patient demographics (`patients > demo`)

---

## 6. Known Limitations

1. **Outbound push failures are not visible in the dashboard**: Push listeners only call `EventAuditLogger` on success. Failures are logged via `SystemLogger::errorLogCaller()` (PHP `error_log`) only.

2. **`proc_order_xmit` excluded from dashboard**: `send_hl7_order()` logs this event on every successful send, duplicating the specific push event. It is excluded from counters and the activity log to avoid double-counting.

3. **MLLP listener "running" detection is approximate**: The dashboard infers listener status from log events (start/stop/receive), not process inspection. If the listener crashes without logging a stop event, the dashboard may show stale status.

4. **`patient_id` is NULL for HL7 log events**: The push listeners don't pass `patient_id` to `newEvent()`. Patient information is only in the base64-encoded `comments` text, which is why the badge uses `FROM_BASE64()` + `LIKE` instead of a direct `patient_id` lookup.

5. **Badge LIKE queries cannot use an index on comments**: The `FROM_BASE64()` + `LIKE` pattern requires a function evaluation on each row. Performance is acceptable because the `event` column filter narrows results first and `LIMIT 1` stops at the first match.

6. **Partner Activity Report requires migration**: If the `partner_id`/`case_id` columns haven't been created by the database upgrade, the report shows a warning instead of data.

---

## 7. Database Impact Summary

**None of these features write any data to the database.** All features are read-only:

| Feature | Reads From | Writes To |
|---------|-----------|-----------|
| HL7 Interface Status Dashboard | `log`, `globals`, `procedure_providers` | Nothing |
| Interfaces Tab (sub-headers, test buttons) | `globals`, `procedure_providers` (TCP test only) | Nothing |
| Partner Activity Report | `documents`, `openemr_postcalendar_events` | Nothing |
| Patient eCW Linked Badge | `log`, `globals` | Nothing |

No new tables, no new columns, no new rows, no additional writes to any table.

---

## 8. Complete File Reference

### New Files

| File | Purpose |
|------|---------|
| `interface/super/hl7_interface_status.php` | HL7 Interface Status Dashboard page |
| `interface/super/hl7_interface_status_ajax.php` | Dashboard AJAX data endpoint |
| `interface/super/hl7_interface_test_ajax.php` | Test Connection AJAX endpoint |
| `interface/reports/partner_activity_report.php` | Partner Activity Report page |

### Modified Files

| File | Changes |
|------|---------|
| `library/globals.inc.php` | New Interfaces tab with sub-headers, test connection buttons, edit provider links, and inline JS |
| `interface/main/tabs/menu/menus/standard.json` | Menu entries for HL7 Interface Status (Admin > System) and Partner Activity (Reports > Clinic) |
| `interface/patient_file/summary/demographics.php` | eCW Linked badge on patient dashboard |

---

## 9. All Related Global Settings

| Setting | Type | Default | Purpose |
|---------|------|---------|---------|
| `mdm_push_enabled` | bool | 0 | Enable MDM document push |
| `mdm_push_provider_id` | text | | Procedure provider ID for MDM endpoint |
| `mdm_push_category_ids` | text | | Comma-separated category IDs to trigger MDM push |
| `mdm_push_txa2_override` | text | | Override TXA-2 document type in MDM messages |
| `mdm_push_template_id` | text | | HL7 template ID for MDM^T02 |
| `mdm_push_template_id_t10` | text | | HL7 template ID for MDM^T10 (replace) |
| `pn_push_enabled` | bool | 0 | Enable Progress Notes ORU push |
| `pn_push_provider_id` | text | | Procedure provider ID for PN endpoint |
| `adt_push_enabled` | bool | 0 | Enable ADT patient push |
| `adt_push_provider_id` | text | | Procedure provider ID for ADT endpoint |
| `siu_push_enabled` | bool | 0 | Enable SIU appointment push |
| `siu_push_provider_id` | text | | Procedure provider ID for SIU endpoint |
| `dft_push_enabled` | bool | 0 | Enable DFT billing push |
| `dft_push_provider_id` | text | | Procedure provider ID for DFT endpoint |
| `adt_push_template_id` | text | | HL7 template ID for ADT generation |
| `siu_push_template_id` | text | | HL7 template ID for SIU generation |
| `dft_push_template_id` | text | | HL7 template ID for DFT^P03 generation |
| `mllp_listener_enabled` | bool | 0 | Enable inbound MLLP listener daemon |
| `mllp_listener_port` | text | 6661 | TCP port for MLLP listener |
| `mllp_listener_allowed_ips` | text | | Comma-separated allowed source IPs (empty = allow all) |
