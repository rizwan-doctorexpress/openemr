# HL7 Interface Status Dashboard

## Overview

The HL7 Interface Status Dashboard provides operational visibility into all HL7 interfaces in the OpenEMR instance. It is accessible via **Admin > System > HL7 Interface Status** and requires the `admin > super` ACL.

The dashboard monitors both outbound push interfaces (ADT, SIU, DFT, MDM, PN) and the inbound MLLP listener, displaying real-time status, message counts, and a filterable activity log.

## Dashboard Sections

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

## Event Types Tracked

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

## Configuration Prerequisites

1. **Global Settings** (Admin > Globals > Interfaces):
   - Enable the desired push interfaces (`adt_push_enabled`, etc.)
   - Set the procedure provider ID for each interface
   - Enable and configure the MLLP listener if receiving inbound messages

2. **Procedure Providers** (Procedures > Providers):
   - Configure the MLLP endpoint (host:port) for each outbound push interface
   - The dashboard reads `remote_host` from the `procedure_providers` table

3. **ACL**: User must have `admin > super` access to view the dashboard

## Known Limitations

1. **Outbound push failures are not visible**: Push listeners only call `EventAuditLogger` on success. Failures are logged via `SystemLogger::errorLogCaller()` (PHP `error_log`) only. The dashboard shows a note about this.

2. **`proc_order_xmit` excluded**: `send_hl7_order()` logs this event on every successful send, duplicating the specific push event. It is excluded from counters and the activity log to avoid double-counting.

3. **MLLP listener "running" detection is approximate**: The dashboard infers listener status from log events (start/stop/receive), not process inspection. If the listener crashes without logging a stop event, the dashboard may show stale status.

4. **`patient_id` is NULL for HL7 log events**: The push listeners don't pass `patient_id` to `newEvent()`. Patient information is only available in the `comments` text.

## Files

| File | Purpose |
|------|---------|
| `interface/super/hl7_interface_status.php` | Main dashboard page |
| `interface/super/hl7_interface_status_ajax.php` | AJAX data endpoint |
| `interface/main/tabs/menu/menus/standard.json` | Menu entry (Admin > System) |

## Related Settings

- `adt_push_enabled`, `adt_push_provider_id`, `adt_push_template_id`
- `siu_push_enabled`, `siu_push_provider_id`, `siu_push_template_id`
- `dft_push_enabled`, `dft_push_provider_id`, `dft_push_template_id`
- `mdm_push_enabled`, `mdm_push_provider_id`, `mdm_push_template_id`, `mdm_push_t10_template_id`, `mdm_push_category_ids`
- `pn_push_enabled`, `pn_push_provider_id`
- `mllp_listener_enabled`, `mllp_listener_port`, `mllp_listener_allowed_ips`

---

## Globals Sub-Headers and Test Connection

### Sub-Headers in Documents Tab

The HL7-related global settings in **Admin > Globals > Interfaces** are organized into visual groups using sub-header dividers:

| Sub-Header | Settings Grouped |
|------------|-----------------|
| **MDM -- Document Push** | `mdm_push_enabled`, `mdm_push_provider_id`, `mdm_push_category_ids`, `mdm_push_txa2_override`, `mdm_push_template_id`, `mdm_push_template_id_t10` |
| **Progress Notes -- ORU Push** | `pn_push_enabled`, `pn_push_provider_id` |
| **ADT -- Patient Push** | `adt_push_enabled`, `adt_push_provider_id` |
| **SIU -- Appointment Push** | `siu_push_enabled`, `siu_push_provider_id` |
| **DFT -- Billing Push** | `dft_push_enabled`, `dft_push_provider_id` |
| **HL7 Message Templates** | `adt_push_template_id`, `siu_push_template_id`, `dft_push_template_id` |
| **MLLP -- Inbound Listener** | `mllp_listener_enabled`, `mllp_listener_port`, `mllp_listener_allowed_ips` |

Sub-headers are implemented as `html_display_section` entries in `library/globals.inc.php` using `GlobalSetting::DATA_TYPE_HTML_DISPLAY_SECTION` with a `render_callback`.

### Test Connection Buttons

Each provider ID field (MDM, PN, ADT, SIU, DFT) has a companion action row that appears below it:

- **Test Connection** button: Sends an AJAX POST to `interface/super/hl7_interface_test_ajax.php` with the procedure provider ID. The endpoint looks up the `remote_host` from `procedure_providers` and attempts a TCP socket connection (5-second timeout). No HL7 data is sent -- it only tests network reachability.
  - Success: green check with "Connected to host:port"
  - Failure: red X with error details
- **Edit Provider** link: Opens `interface/orders/procedure_provider_edit.php?ppid=N` in a new tab.
- If no provider ID is configured, a muted message appears: "Set a Provider ID above to enable connection testing".

### Files

| File | Purpose |
|------|---------|
| `library/globals.inc.php` | Sub-header entries, action rows, and JS |
| `interface/super/hl7_interface_test_ajax.php` | AJAX endpoint for TCP connection testing |

---

## Partner Activity Report

### Overview

The Partner Activity Report provides visibility into document and appointment data grouped by `partner_id` and `case_id`. This is useful for multi-partner tenancy where different external systems share the same OpenEMR instance.

### Access

**Reports > Clinic > Partner Activity** (requires `admin > super` ACL).

### What It Shows

**Documents by Partner** table:
- Partner ID, Case ID, Document Count, Earliest Date, Latest Date
- Groups documents from the `documents` table by `partner_id` and `case_id`
- Entries with no partner/case show as "(none)"

**Appointments by Case** table:
- Case ID, Appointment Count, Earliest Date, Latest Date
- Groups appointments from `openemr_postcalendar_events` by `case_id`
- Entries with no case show as "(none)"

Both tables include summary totals and support DataTables sorting/search/pagination.

### Filters

- Optional date range filter (From/To dates) restricts both document dates and appointment dates.

### SQL Sources

- Documents: `SELECT ... FROM documents WHERE deleted = 0 GROUP BY partner_id, case_id`
- Appointments: `SELECT ... FROM openemr_postcalendar_events WHERE pc_eventstatus != 0 GROUP BY case_id`

### Files

| File | Purpose |
|------|---------|
| `interface/reports/partner_activity_report.php` | Report page |
| `interface/main/tabs/menu/menus/standard.json` | Menu entry (Reports > Clinic) |

---

## Patient Integration Badges (eCW Linked)

### Overview

When viewing a patient's demographics page, clinicians can see at a glance whether the patient has been synced via HL7 interfaces. An "eCW Linked" badge appears below the dashboard heading when sync activity is detected.

### Where It Appears

**Patient > Dashboard** (`interface/patient_file/summary/demographics.php`), immediately after the dashboard header and before the horizontal navigation menu.

### Badge Display

- **eCW Linked** (blue info badge): Indicates the patient has HL7 sync activity
- **ADT** with up/down arrow: ADT push sent (arrow-up) or ADT inbound received (arrow-down)
- **SIU** with up/down arrow: SIU push sent (arrow-up) or SIU inbound received (arrow-down)

Example: `[eCW Linked] [ADT ^] [SIU ^]` for a patient synced outbound via both ADT and SIU.

### How It Works

The badge queries the `log` table using LIKE patterns against the `comments` field:

| Check | Event | Pattern |
|-------|-------|---------|
| ADT sent | `adt_patient_push` | `%Patient PID: {pid}%` |
| ADT received | `mllp_adt_receive` | `%PID: {pid}%` |
| SIU sent | `siu_appt_push` | `%Patient: {pid}%` |
| SIU received | `mllp_siu_receive` | `%patient={pid}%` |

Each query uses `LIMIT 1` for existence checking only.

### Conditions

- Badges only appear if the corresponding push interface is enabled in globals (`adt_push_enabled`, `siu_push_enabled`)
- If neither interface is enabled, no badges are shown regardless of log data
- If the patient has no sync activity, no badges appear

### Files

| File | Change |
|------|--------|
| `interface/patient_file/summary/demographics.php` | Badge rendering logic |
