# SENAITE DiagnosticReport Poller - Complete Technical Guide

## Table of Contents

1. [Overview](#overview)
2. [Architecture & Data Flow](#architecture--data-flow)
3. [Components](#components)
4. [Channel Script Deep Dive](#channel-script-deep-dive)
5. [Polling Mechanism](#polling-mechanism)
6. [Watermark (Last Updated Timestamp)](#watermark-last-updated-timestamp)
7. [Stop / Resume Mechanism](#stop--resume-mechanism)
8. [FHIR R5 Endpoints & API Calls](#fhir-r5-endpoints--api-calls)
9. [PDF Extraction](#pdf-extraction)
10. [ORU^R01 Structured Results](#orur01-structured-results)
11. [MDM^T02 HL7 Message Construction](#mdmt02-hl7-message-construction)
12. [MLLP Delivery to OpenEMR](#mllp-delivery-to-openemr)
13. [OpenEMR Result Processing](#openemr-result-processing)
14. [Docker Volumes & Persistent Storage](#docker-volumes--persistent-storage)
15. [Deployment Guide](#deployment-guide)
16. [Operations Guide](#operations-guide)
17. [Troubleshooting](#troubleshooting)
18. [Known Issues & Fixes Applied](#known-issues--fixes-applied)

---

## Overview

The **SENAITE DiagnosticReport Poller** is an OIE (Open Integration Engine v4.5.2) channel that automatically retrieves finalized lab diagnostic reports from SENAITE LIMS, converts them into HL7 messages, and delivers them to OpenEMR via MLLP protocol. It produces two message types per report:

- **ORU^R01** -- Structured lab results (individual test values, units, reference ranges, abnormal flags) stored as discrete data in `procedure_report` / `procedure_result` tables
- **MDM^T02** -- PDF document attachment stored under the patient's document chart

**Channel Details:**
- **Channel Name:** `CH-SENAITE_DiagnosticReport_Poller`
- **Channel ID:** `ch-senaite-dr-poller-v3`
- **Type:** JavaScript Reader (Source Connector)
- **Destination:** Unused (all work done in source script)
- **Initial State:** STARTED (auto-starts on OIE boot)

**What It Does (Summary):**
1. Polls SENAITE LIMS FHIR R5 API every 60 seconds for new/updated DiagnosticReports
2. Filters reports to only process those with a patient reference
3. Resolves patient details (PID, name) from SENAITE
4. Extracts the placer order number (OpenEMR `procedure_order_id`) from report identifiers
5. Fetches individual Observation resources for each report (structured lab values)
6. Builds an HL7 ORU^R01 message with OBX segments for each observation and sends via MLLP
7. Downloads the PDF attachment from each report
8. Builds an HL7 MDM^T02 message with the PDF embedded as Base64 in OBX segment
9. Sends the MDM message via MLLP to OpenEMR's MLLP listener on port 6661
10. OpenEMR stores structured results in `procedure_result` and the PDF as a patient document

---

## Architecture & Data Flow

```
+------------------+        FHIR R5 / HTTPS         +------------------+
|                  | <-----------------------------> |                  |
|   SENAITE LIMS   |   GET DiagnosticReport          |   OIE Channel    |
|   (Lab System)   |   GET Patient/{uuid}            | (DR Poller v3)   |
|                  |   GET Observation/{id}           |                  |
|                  |   GET PDF attachment             |                  |
+------------------+                                 +--------+---------+
                                                              |
                                                     ORU^R01 (structured results)
                                                     MDM^T02 (PDF document)
                                                     via MLLP (port 6661)
                                                              |
                                                     +--------v---------+
                                                     |                  |
                                                     |    OpenEMR       |
                                                     | (MLLP Listener)  |
                                                     |                  |
                                                     | ORU -> procedure |
                                                     |   _report/result |
                                                     | MDM -> patient   |
                                                     |   document (PDF) |
                                                     +------------------+

  Stop/Resume Control:

  +----------+   HTTP GET ?action=stop/start/status   +--------------------+
  |  Caller  | -------------------------------------> | SENAITE_DR_Control |
  | (curl)   |   port 4080                            | (HTTP Listener)    |
  +----------+                                        +--------+-----------+
                                                               |
                                                      globalMap.put('SENAITE_DR_STOP', ...)
                                                               |
                                                      globalMap.get('SENAITE_DR_STOP')
                                                               |
                                                      +--------v-----------+
                                                      | DR Poller checks   |
                                                      | isPaused() on each |
                                                      | loop iteration     |
                                                      +--------------------+
```

### Network Topology (Docker)

```
Docker Network: healthcare_setup_default

+------------------+     +------------------+     +------------------+
|   oie            |     |  openemr         |     |  senaite (ext)   |
|  172.20.0.3      |     |  172.20.0.x      |     |  lab.doctors     |
|                  |     |                  |     |  express.ky      |
|  Port 8443 (API) |     |  Port 6661 (MLLP)|     |  Port 443 (HTTPS)|
|  Port 8080 (Web) |     |  Port 80/443     |     |                  |
|  Port 4080 (Ctrl)|     |                  |     |                  |
+------------------+     +------------------+     +------------------+
        |                        ^                         ^
        |   MLLP via             |                         |
        +---host.docker.internal-+   HTTPS FHIR R5         |
        +----------------------------------------------+
```

- **OIE -> SENAITE:** HTTPS on port 443 (external URL: `https://lab.doctorsexpress.ky`)
- **OIE -> OpenEMR:** MLLP on port 6661 via `host.docker.internal` (Docker host networking)

---

## Components

### 1. OIE Poller Channel (Source)
- **File:** `CH-SENAITE_DiagnosticReport_Poller.xml`
- **Channel ID:** `ch-senaite-dr-poller-v3`
- **Location:** `/Users/apple/Desktop/Archive 4/healthcare_setup/oie/channels/`
- **Deployed to OIE via REST API**

### 2. OIE Control Channel (Stop / Resume)
- **File:** `SENAITE_DR_Control.xml`
- **Channel ID:** `senaite-dr-control-v1`
- **Location:** `/Users/apple/Desktop/Archive 4/healthcare_setup/oie/channels/`
- **Type:** HTTP Listener on port `4080`
- **Purpose:** Accepts HTTP requests to stop/resume polling via `globalMap`
- **Deployed to OIE via REST API**

### 3. MLLP Listener (Destination)
- **File:** `library/mllp_listener.php` (inside OpenEMR codebase)
- **Runs as:** PHP CLI daemon inside the OpenEMR container
- **Listens on:** Port 6661
- **Must be started manually** (not auto-started by default):
  ```bash
  # Foreground (for debugging):
  docker exec development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/library/mllp_listener.php

  # Background (for normal operation):
  docker exec -d development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/library/mllp_listener.php

  # Stop:
  docker exec development-easy-openemr-1 pkill -f mllp_listener.php
  ```

### 4. SENAITE LIMS (External)
- **URL:** `https://lab.doctorsexpress.ky`
- **FHIR R5 Endpoint:** `https://lab.doctorsexpress.ky/@@FHIR/r5`
- **Auth:** Basic Authentication (`admin:xT4nFHQqR91yfQgd`)

### 5. Persistent Storage Files (on OIE Docker volume)
- **Watermark file:** `/opt/engine/appdata/senaite_dr_watermark.txt`
- **Stop flag file (fallback):** `/opt/engine/appdata/senaite_dr_stop.txt`
- **Docker volume:** `healthcare_setup_oie_appdata` -> `/opt/engine/appdata`

---

## Channel Script Deep Dive

The entire channel logic runs inside the **JavaScript Reader source connector**. There is no transformer or destination processing -- everything is self-contained in the source script.

### Script Structure

```
1.  Configuration constants (URLs, credentials, ports, file paths)
2.  Helper functions:
    - saveWatermark(ts) / loadWatermark()     -- watermark persistence
    - isPaused()                               -- checks globalMap then file fallback
    - isInterrupted()                          -- thread interrupt check
    - sleepChunked(totalMs)                    -- interruptible sleep
    - httpsGet(url, user, pass)               -- HTTPS GET returning string body
    - httpsGetBytes(url, user, pass)           -- HTTPS GET returning byte array
    - sendMLLP(host, port, hl7)               -- raw MLLP sender
    - resolvePatient(patientRef)              -- FHIR Patient lookup with cache
    - extractPlacerOrder(fullDr)              -- extract OpenEMR order ID from identifiers
    - fetchObservations(resultRefs)           -- fetch Observation resources for structured results
    - mapFhirStatusToHL7(fhirStatus)          -- convert FHIR status to HL7 OBR-25 code
    - escapeHL7(s)                             -- escape HL7 special chars (^, |, \)
    - buildORU(pid, lastName, firstName, ...)  -- HL7 ORU^R01 builder (structured results)
    - buildMDM(pid, lastName, firstName, ...)  -- HL7 MDM^T02 builder (PDF document)
3.  Startup banner (logs target, MLLP, interval)
4.  Main while() loop:
    - Check isPaused() -> skip if paused
    - Load watermark (memory -> file -> 24h fallback)
    - FHIR search for DiagnosticReports since watermark
    - For each report:
      a. Resolve patient
      b. Extract placer order number
      c. Fetch Observations -> build ORU^R01 -> send MLLP
      d. Fetch PDF -> build MDM^T02 -> send MLLP
    - Save watermark (current time)
    - Log poll summary with counters
    - Sleep 60 seconds
5.  Shutdown banner
```

### Configuration Constants

| Constant | Value | Description |
|----------|-------|-------------|
| `POLL_INTERVAL` | `60000` (60s) | Time between polls |
| `SLEEP_CHUNK` | `2000` (2s) | Sleep granularity for interrupt checks |
| `SENAITE_BASE` | `https://lab.doctorsexpress.ky` | SENAITE LIMS base URL |
| `SENAITE_USER` | `admin` | SENAITE API username |
| `SENAITE_PASS` | `xT4nFHQqR91yfQgd` | SENAITE API password |
| `MLLP_HOST` | `host.docker.internal` | OpenEMR MLLP host (Docker host) |
| `MLLP_PORT` | `6661` | OpenEMR MLLP listener port |
| `WATERMARK_FILE` | `/opt/engine/appdata/senaite_dr_watermark.txt` | Watermark persistence file |
| `STOP_FLAG_FILE` | `/opt/engine/appdata/senaite_dr_stop.txt` | File-based stop flag (fallback) |
| `SENAITE_DR_STOP` | `globalMap` key | Primary stop flag (set by control channel) |

---

## Polling Mechanism

### Why Self-Looping?

OIE's built-in poll scheduler is unreliable -- it stalls after the first poll for JavaScript Reader connectors. To work around this:

1. **`pollOnStart=true`** and **`pollingFrequency=5000`** are set in the channel XML
2. This fires the script once, 5 seconds after deployment
3. The script enters a `while (!isInterrupted())` loop
4. Inside the loop, it does its own timing with `sleepChunked(60000)`
5. The loop only exits when the channel is stopped/undeployed (thread interrupted)

### Poll Lifecycle

```
Channel Starts
    |
    v
[Startup Banner] -- logs target, MLLP, interval
    |
    v
while (!isInterrupted()) {
    |
    +-- isPaused()? --> yes: log PAUSED, sleep, continue
    |
    +-- POLL #N
    |   |
    |   +-- Load watermark (memory -> file -> 24h default)
    |   +-- FHIR GET DiagnosticReport?_lastUpdated=gt{watermark}
    |   +-- Filter bundle entries to resourceType=DiagnosticReport only
    |   +-- No results? -> log, sleep, continue
    |   +-- For each DiagnosticReport:
    |   |   +-- Log report details (ID, status, patient ref)
    |   |   +-- Skip if no patient reference
    |   |   +-- Resolve patient (FHIR Patient/{uuid})
    |   |   +-- Extract placer order number from identifiers
    |   |   +-- Fetch Observations (structured lab values)
    |   |   +-- Build ORU^R01 with OBX per observation
    |   |   +-- Send ORU via MLLP -> OpenEMR stores in procedure_result
    |   |   +-- Fetch full DiagnosticReport for PDF
    |   |   +-- Extract PDF (inline base64 or download URL)
    |   |   +-- Build MDM^T02 HL7 message
    |   |   +-- Send MDM via MLLP -> OpenEMR stores PDF document
    |   |   +-- Log result (AA=accepted, AE=rejected, DOWN=error)
    |   |
    |   +-- Save watermark (current time -> memory + file)
    |   +-- Log POLL SUMMARY with all counters
    |
    +-- sleepChunked(60000) -- interruptible 60s sleep
}
    |
    v
[Shutdown Banner] -- logs total poll count
```

### sleepChunked() Function

Instead of `Thread.sleep(60000)` which would block for the full duration and ignore interrupts:

```javascript
function sleepChunked(totalMs) {
    var end = System.currentTimeMillis() + totalMs;
    while (System.currentTimeMillis() < end) {
        if (isInterrupted()) return false;
        var chunk = Math.min(2000, remaining);
        Thread.sleep(chunk);  // sleep 2s at a time
    }
    return true;
}
```

This allows the thread to respond to interrupts (channel stop/undeploy) within 2 seconds instead of waiting the full 60 seconds.

---

## Watermark (Last Updated Timestamp)

The watermark ensures we only fetch DiagnosticReports that are new or updated since the last successful poll. Without it, every poll would re-fetch all 35+ reports.

### Watermark Loading Priority

On each poll, the watermark is loaded in this order:

```
1. In-memory (globalChannelMap.get('senaite_dr_lastTs'))
   - Fastest, survives between polls within the same session
   - Lost on channel restart/OIE restart

2. File (/opt/engine/appdata/senaite_dr_watermark.txt)
   - Survives OIE restarts (on persistent Docker volume)
   - Read if in-memory value is empty

3. Default: 24 hours ago
   - Used only on very first run (no watermark anywhere)
   - Looks back 24h to catch any recent reports
```

### Watermark Saving

After each successful poll (regardless of whether reports were found), the current timestamp is saved:

```javascript
var wmSdf = new SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ssXXX");
wmSdf.setTimeZone(TimeZone.getTimeZone('America/Cayman'));
var nowIso = wmSdf.format(new Date());
globalChannelMap.put('senaite_dr_lastTs', nowIso);  // in-memory
saveWatermark(nowIso);                                // file
```

**Important:** The watermark uses **Cayman timezone** (`America/Cayman`, offset `-05:00`) to match SENAITE's `_lastUpdated` format. SENAITE's FHIR R5 does a **naive string comparison** on the `_lastUpdated` filter -- it does NOT normalize timezones. If the watermark used UTC (`Z`) and SENAITE timestamps use `-05:00`, the filter would silently miss or duplicate reports.

### Watermark File Location

```
Container path: /opt/engine/appdata/senaite_dr_watermark.txt
Docker volume:  healthcare_setup_oie_appdata
Content:        Single line, ISO 8601 timestamp (Cayman timezone)
Example:        2026-06-24T03:53:51-05:00
```

### Verifying the Watermark

```bash
# Check current watermark
docker exec oie cat /opt/engine/appdata/senaite_dr_watermark.txt

# Reset watermark (to re-fetch all reports from last 24h)
docker exec oie rm /opt/engine/appdata/senaite_dr_watermark.txt
# Then restart OIE or wait for next poll
```

---

## Stop / Resume Mechanism

The channel can be paused and resumed **live** (without restarting OIE) using a dedicated **control channel** that sets a `globalMap` flag via HTTP API.

### Architecture

This follows the same pattern as the eCW SFTP channels (`ECW_SFTP_Control` + `SFTP_eCW_Documents_to_OpenEMR`):

```
                HTTP (port 4080)                    globalMap (in-memory)
  Caller  --------------------------->  SENAITE_DR_Control  ---------> globalMap.put('SENAITE_DR_STOP', 'true'/'false')
  (curl)    ?action=stop/start/status    (HTTP Listener)                         |
                                                                                 |
                                                                     globalMap.get('SENAITE_DR_STOP')
                                                                                 |
                                                                    CH-SENAITE_DiagnosticReport_Poller
                                                                       (checks on every loop iteration)
```

Both channels run inside the same OIE JVM, so `globalMap` is shared in-memory between them.

### How isPaused() Works

The poller's `isPaused()` function checks two sources in order:

```javascript
function isPaused() {
    // 1. Check globalMap first (set by SENAITE_DR_Control channel via HTTP)
    var flag = globalMap.get('SENAITE_DR_STOP');
    if (flag != null && '' + flag === 'true') return true;

    // 2. Fall back to file-based stop flag (for Docker exec scenarios)
    try {
        var f = new java.io.File(STOP_FLAG_FILE);
        if (!f.exists()) return false;
        var br = new java.io.BufferedReader(new java.io.FileReader(f));
        var line = '' + br.readLine();
        br.close();
        if (line.trim() === 'true') return true;
    } catch(e) {}
    return false;
}
```

- **Primary:** `globalMap.get('SENAITE_DR_STOP')` -- set by the control channel HTTP API
- **Fallback:** File `/opt/engine/appdata/senaite_dr_stop.txt` -- for `docker exec` scenarios
- If either source returns `true` -> channel is PAUSED (logs "PAUSED by SENAITE_DR_STOP flag")
- When transitioning from paused to running, it logs "RESUMED - polling again"

### Control Channel (SENAITE_DR_Control)

The control channel is a lightweight HTTP Listener that accepts GET requests and sets the `globalMap` flag:

- **Channel:** `SENAITE_DR_Control` (`senaite-dr-control-v1`)
- **Port:** `4080`
- **Context path:** `/senaite-dr-control/`
- **Response content type:** `application/json`

The postprocessor script reads the `action` query parameter and sets `globalMap.put('SENAITE_DR_STOP', ...)` accordingly.

### API Calls (Primary Method)

**IMPORTANT:** URLs require a trailing slash before the query string (OIE returns a 302 redirect without it). Alternatively, use `curl -L` to follow redirects.

#### Check Status

```bash
curl http://localhost:4080/senaite-dr-control/?action=status
```

Response:
```json
{"status":"info","senaite_dr_stop":"not set","message":"Polling is ACTIVE"}
```

#### Stop Polling

```bash
curl http://localhost:4080/senaite-dr-control/?action=stop
```

Response:
```json
{"status":"stopped","message":"SENAITE DR polling will pause within 2 seconds","senaite_dr_stop":"true"}
```

The poller will log `PAUSED by SENAITE_DR_STOP flag` on its next loop check (within 2 seconds of the current sleep cycle).

#### Resume Polling

```bash
curl http://localhost:4080/senaite-dr-control/?action=start
```

Response:
```json
{"status":"started","message":"Stop flag cleared. Polling will resume within 60 seconds.","senaite_dr_stop":"false"}
```

The poller will log `RESUMED - polling again` and immediately begin the next poll cycle.

### File-Based Fallback

If you don't have HTTP access to the OIE container but do have `docker exec` access:

```bash
# STOP polling
docker exec oie sh -c 'echo "true" > /opt/engine/appdata/senaite_dr_stop.txt'

# RESUME polling
docker exec oie sh -c 'echo "false" > /opt/engine/appdata/senaite_dr_stop.txt'

# Check current state
docker exec oie cat /opt/engine/appdata/senaite_dr_stop.txt
```

### Full Channel Stop/Start via OIE REST API

For a full stop/start of the channel (not just pausing the poll loop), use the OIE REST API:

```bash
# Login
curl -s -k -c /tmp/oie_cookies.txt \
  -X POST "https://OIE_HOST:8443/api/users/_login" \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d "username=admin&password=admin"

# STOP the channel entirely
curl -s -k -b /tmp/oie_cookies.txt \
  -X POST "https://OIE_HOST:8443/api/channels/ch-senaite-dr-poller-v3/_stop" \
  -H "X-Requested-With: XMLHttpRequest"

# START the channel
curl -s -k -b /tmp/oie_cookies.txt \
  -X POST "https://OIE_HOST:8443/api/channels/ch-senaite-dr-poller-v3/_start" \
  -H "X-Requested-With: XMLHttpRequest"
```

### Comparison of Stop Methods

| Feature | Control Channel API (port 4080) | File Flag (`senaite_dr_stop.txt`) | OIE REST API (port 8443) |
|---------|--------------------------------|----------------------------------|--------------------------|
| Channel state | STARTED (paused) | STARTED (paused) | STOPPED |
| Pause response | Within 2 seconds | Within 60 seconds | Immediate |
| Resume response | Within 60 seconds | Within 60 seconds | Immediate on start |
| Watermark | Preserved | Preserved | Preserved (on volume) |
| Survives OIE restart | No (globalMap cleared) | Yes (on volume) | Auto-starts (`initialState=STARTED`) |
| Requires | HTTP access to port 4080 | `docker exec` access | OIE API access (port 8443) |
| Auth required | None | Docker access | OIE admin login |

---

## FHIR R5 Endpoints & API Calls

### 1. Search DiagnosticReports

```
GET https://lab.doctorsexpress.ky/@@FHIR/r5/DiagnosticReport
    ?_lastUpdated=gt{watermark_timestamp}
    &_summary=true

Headers:
  Authorization: Basic {base64(admin:xT4nFHQqR91yfQgd)}
  Accept: application/fhir+json
```

**Note:** The `_include=Observation:result` parameter is intentionally **not** used. Including it would cause SENAITE to return all referenced Observation resources alongside DiagnosticReports, inflating `bundle.entry` count (e.g., 3 reports + 12 observations = 15 entries). The poller only needs DiagnosticReport resources. As a safety net, the script also filters `bundle.entry` by `resource.resourceType === 'DiagnosticReport'` before processing.

**Response:** FHIR Bundle containing DiagnosticReport resources.

Each DiagnosticReport has:
- `id` - SENAITE internal ID
- `status` - `registered`, `preliminary`, `final`, etc.
- `subject.reference` - `Patient/{uuid}` (may be missing for unassigned reports)
- `identifier[]` - includes the placer order number (OpenEMR procedure_order_id) with `use=secondary`
- `result[]` - references to Observation resources (structured lab values)
- `meta.lastUpdated` - last modification timestamp (Cayman timezone, `-05:00`)
- `presentedForm[]` - PDF attachments (inline base64 or download URL)

### 2. Fetch Full DiagnosticReport (for PDF and Observations)

```
GET https://lab.doctorsexpress.ky/@@FHIR/r5/DiagnosticReport/{id}

Headers:
  Authorization: Basic {base64(admin:xT4nFHQqR91yfQgd)}
  Accept: application/fhir+json
```

**Response:** Full DiagnosticReport with `presentedForm` containing the PDF and `result[]` containing Observation references.

### 3. Fetch Observation (Structured Lab Value)

```
GET https://lab.doctorsexpress.ky/@@FHIR/r5/Observation/{id}

Headers:
  Authorization: Basic {base64(admin:xT4nFHQqR91yfQgd)}
  Accept: application/fhir+json
```

**Response:** FHIR Observation resource with:
- `code.coding[0].code` - LOINC code (e.g., `6690-2` for WBC)
- `code.coding[0].display` - Test name (e.g., `Leukocytes`)
- `valueQuantity.value` - Result value (e.g., `7.5`)
- `valueQuantity.unit` - Unit (e.g., `x10^3/uL`)
- `referenceRange[0].low/high` - Reference range (if provided by SENAITE)
- `interpretation[0].coding[0].code` - Abnormal flag (H, L, etc.)
- `status` - `final`, `preliminary`, etc.

### 4. Resolve Patient

```
GET https://lab.doctorsexpress.ky/@@FHIR/r5/Patient/{uuid}

Headers:
  Authorization: Basic {base64(admin:xT4nFHQqR91yfQgd)}
  Accept: application/fhir+json
```

**Response:** FHIR Patient resource with:
- `identifier[0].value` - Patient ID (PID) used for matching in OpenEMR
- `name[0].given[0]` - First name
- `name[0].family` - Last name

### Patient Cache

Resolved patients are cached in `globalChannelMap` (in-memory) using a `ConcurrentHashMap` to avoid redundant API calls:

```javascript
var cache = globalChannelMap.get('patientCache');
// Key: Patient UUID, Value: { pid, firstName, lastName, uuid }
```

The cache is cleared on channel restart.

---

## PDF Extraction

The channel supports two PDF attachment methods from SENAITE's FHIR response:

### Method 1: Inline Base64

The `presentedForm` contains the PDF data directly:

```json
{
  "presentedForm": [{
    "contentType": "application/pdf",
    "data": "JVBERi0xLjQK..."
  }]
}
```

### Method 2: Download URL

The `presentedForm` contains a URL to download the PDF:

```json
{
  "presentedForm": [{
    "contentType": "application/pdf",
    "url": "https://lab.doctorsexpress.ky/@@API/senaite/v1/..."
  }]
}
```

The script downloads the PDF bytes via `httpsGetBytes()` and Base64-encodes them.

### Processing Order

1. Check for inline `data` first (preferred, no extra HTTP call)
2. Fall back to `url` download if no inline data
3. Skip the report if neither is available (counted as `skipNoPdf`)

---

## ORU^R01 Structured Results

The channel builds ORU^R01 messages to deliver structured lab results (discrete values) to OpenEMR, in addition to the MDM^T02 PDF document.

### Observation Fetching

The `fetchObservations()` function iterates over the DiagnosticReport's `result[]` references and fetches each Observation individually:

```javascript
function fetchObservations(resultRefs) {
    var observations = [];
    for (var r = 0; r < resultRefs.length; r++) {
        var ref = '' + resultRefs[r].reference;
        var obsId = ref.replace(/^Observation\//, '');
        var obsResult = httpsGet(SENAITE_BASE + '/@@FHIR/r5/Observation/' + obsId, ...);
        var obs = JSON.parse(obsResult.body);
        // Extract: code, display, value, unit, valueType, range, flag, status
        observations.push({ code, display, value, unit, valueType, range, flag, status });
    }
    return observations;
}
```

For each Observation, the following fields are extracted:

| Field | Source | Example |
|-------|--------|---------|
| `code` | `obs.code.coding[0].code` | `6690-2` |
| `display` | `obs.code.coding[0].display` | `Leukocytes` |
| `value` | `obs.valueQuantity.value` or `obs.valueString` | `7.5` |
| `unit` | `obs.valueQuantity.unit` or `.code` | `x10^3/uL` |
| `valueType` | `NM` for quantities, `ST` for strings | `NM` |
| `range` | `obs.referenceRange[0].low`-`high` | `4.5-11.0` |
| `flag` | `obs.interpretation[0].coding[0].code` | `H` (high) |
| `status` | Mapped from FHIR to HL7 via `mapFhirStatusToHL7()` | `F` (final) |

### Placer Order Number Extraction

The `extractPlacerOrder()` function finds the OpenEMR `procedure_order_id` from the DiagnosticReport's identifiers. SENAITE stores this as a `secondary` identifier:

```javascript
function extractPlacerOrder(fullDr) {
    if (fullDr.identifier) {
        for (var k = 0; k < fullDr.identifier.length; k++) {
            if (fullDr.identifier[k].use === 'secondary') {
                return '' + fullDr.identifier[k].value;  // e.g., "0035"
            }
        }
    }
    return '';
}
```

This value is placed into OBR-2 (Placer Order Number) so OpenEMR can match results to the original order.

### HL7 Escaping

The `escapeHL7()` function prevents HL7 special characters in data values from corrupting the message structure:

```javascript
function escapeHL7(s) {
    if (!s) return '';
    s = '' + s;
    s = s.replace(/\\/g, '\\E\\');   // \ -> \E\
    s = s.replace(/\^/g, '\\S\\');   // ^ -> \S\
    s = s.replace(/\|/g, '\\F\\');   // | -> \F\
    return s;
}
```

This is critical for units like `x10^3/uL` where the `^` would otherwise be interpreted as an HL7 component separator, truncating the unit to just `x10`. On the OpenEMR side, `rhl7Text()` in `receive_hl7_results.inc.php` reverses these escapes:

```php
function rhl7Text($s) {
    $s = str_replace('\\S\\', '^', $s);  // \S\ -> ^
    $s = str_replace('\\F\\', '|', $s);  // \F\ -> |
    // ...
}
```

### ORU^R01 Message Structure

```
MSH|^~\&|OIE_SENAITE|SENAITE LIMS (NARALabs)|OPENEMR|FAC|{timestamp}||ORU^R01|{ctrl_id}|P|2.3
PID|1|{pid}|{pid}||{lastName}^{firstName}||||||||||||
OBR|1|{placerOrder}||{drCode}^{drDisplay}^LN|||{timestamp}|||||||||||||||{timestamp}|||{hl7Status}
OBX|1|NM|6690-2^Leukocytes^LN||7.5|x10\S\3/uL||N|||F
OBX|2|NM|789-8^Erythrocytes^LN||4.8|x10\S\6/uL||N|||F
OBX|3|NM|718-7^Hemoglobin^LN||14.2|g/dL||||F
...
```

### Key OBR Fields

| Position | Field | Value | Description |
|----------|-------|-------|-------------|
| OBR-2 | Placer Order Number | `0035` | OpenEMR `procedure_order_id` (zero-padded) |
| OBR-4 | Universal Service ID | `30954-2^...^LN` | SENAITE DiagnosticReport code |
| OBR-7 | Observation Date/Time | `20260703135500` | Timestamp of the report |
| OBR-22 | Results Rpt/Status Chng Date/Time | `20260703135500` | Report date (populates "Reported" column in OpenEMR) |
| OBR-25 | Result Status | `F` | `F`=final, `P`=preliminary, `C`=corrected |

### Key OBX Fields

| Position | Field | Example | Description |
|----------|-------|---------|-------------|
| OBX-2 | Value Type | `NM` | `NM`=numeric, `ST`=string |
| OBX-3 | Observation Identifier | `6690-2^Leukocytes^LN` | LOINC code and display name |
| OBX-5 | Observation Value | `7.5` | Result value (escaped via `escapeHL7()`) |
| OBX-6 | Units | `x10\S\3/uL` | Units (escaped -- `\S\` represents `^`) |
| OBX-7 | Reference Range | `4.5-11.0` | Normal range (escaped, if provided by SENAITE) |
| OBX-8 | Abnormal Flags | `H` | `H`=high, `L`=low, empty=normal |
| OBX-11 | Observation Result Status | `F` | `F`=final, `P`=preliminary |

### SENAITE's Single-OBR Pattern

SENAITE sends **one OBR** with a generic code (`30954-2`, "Relevant diagnostic tests/laboratory data note") containing **all** observations regardless of which ordered test they belong to. For multi-test orders (e.g., CBC + CRP + SPEP), all OBX segments appear under the same OBR.

OpenEMR handles routing each OBX to the correct ordered test via the `rhl7BuildBidiSeqMap()` function (see [OpenEMR Result Processing](#openemr-result-processing)).

---

## MDM^T02 HL7 Message Construction

The `buildMDM()` function creates an HL7 v2.3 MDM^T02 (Medical Document Management - Original Document Notification) message.

### Message Structure

```
MSH|^~\&|OIE_SENAITE|SENAITE_LIMS|OPENEMR|FAC|{timestamp}||MDM^T02|{ctrl_id}|P|2.3
PID|1|{pid}|{pid}||{lastName}^{firstName}||||||||||||
TXA|1|SENAITE Diagnostic Reports|AP|{timestamp}|||||||||{doc_id}||||DR_{report_id}.pdf|AU
OBX|1|ED|DOC001^Document Content||OIE_SENAITE^Application^PDF^Base64^{base64_pdf}||||||F
```

### Segment Details

| Segment | Purpose |
|---------|---------|
| **MSH** | Message header: sending/receiving app, message type MDM^T02, control ID |
| **PID** | Patient identification: PID from SENAITE, patient name |
| **TXA** | Transcription header: document category = "SENAITE Diagnostic Reports", document ID, filename |
| **OBX** | Observation: embedded PDF as Base64-encoded ED (Encapsulated Data) |

### Key Fields

- **Control ID:** `SENAITE_DR_{timestamp}_{random}` - unique message identifier
- **Document ID:** `DR_{senaite_report_id}` - links back to SENAITE
- **Category:** `SENAITE Diagnostic Reports` - document category in OpenEMR
- **Filename:** `DR_{report_id}.pdf`

---

## MLLP Delivery to OpenEMR

### MLLP Protocol

MLLP (Minimal Lower Layer Protocol) wraps HL7 messages for TCP transmission:

```
<SB>{HL7 message}<EB><CR>

SB = Start Block (0x0B)
EB = End Block (0x1C)
CR = Carriage Return (0x0D)
```

### sendMLLP() Function

```javascript
function sendMLLP(host, port, hl7) {
    // 1. Open TCP socket to host:port (10s connect timeout)
    // 2. Send: SB + HL7 bytes + EB + CR
    // 3. Read response until EB or EOF (120s read timeout)
    // 4. Parse ACK: AA (accepted), AE (error), AR (rejected), UNKNOWN
    // 5. Close socket
}
```

### ACK Response Codes

| Code | Meaning | Action |
|------|---------|--------|
| **AA** | Application Accept | Document stored in OpenEMR |
| **AE** | Application Error | OpenEMR rejected (check error in ACK) |
| **AR** | Application Reject | OpenEMR rejected the message |
| **UNKNOWN** | No standard ACK | Message sent but response unrecognized |
| **DOWN** | Connection failed | MLLP listener not running or unreachable |

### OpenEMR MLLP Listener

The MLLP listener (`mllp_listener.php`) is a PHP CLI daemon that:

1. Listens on port 6661 for incoming MLLP connections
2. Parses the HL7 message type
3. For ORU^R01: resolves lab_id from MSH-4, uses bidirectional mode for order matching, stores structured results
4. For MDM^T02: extracts the PDF from OBX, creates a document in OpenEMR
5. Returns an HL7 ACK (AA on success, AE on error)

**Critical Fix Applied:** The listener runs as a CLI daemon without a web session. The following was added to prevent `authUserID` errors:

```php
if (empty($_SESSION['authUserID'])) {
    $_SESSION['authUserID'] = 1;
    $_SESSION['authUser'] = 'admin';
    $_SESSION['authProvider'] = 'Default';
}
```

**Production Note:** The MLLP listener must be started after every OpenEMR container restart. For production, add it to the container's entrypoint script or use a supervisor process.

---

## OpenEMR Result Processing

When the MLLP listener receives an ORU^R01 message from the SENAITE poller, several OpenEMR-side enhancements route the structured results to the correct procedure order and test.

### Lab ID Resolution (`mllp_resolve_lab_id`)

The MLLP listener resolves the sending lab from MSH-4 (Sending Facility):

```php
function mllp_resolve_lab_id($hl7) {
    // Extract MSH-4 (Sending Facility) from the HL7 message
    // Look up procedure_providers WHERE name = MSH-4
    // Return ppid if found, or 0 if not
}
```

For SENAITE messages, MSH-4 = `SENAITE LIMS (NARALabs)`, which must match `procedure_providers.name` in the OpenEMR database.

### Bidirectional Mode Selection

When the lab_id is resolved (known sender) and OBR-2 contains a placer order number:

```php
$lab_id = mllp_resolve_lab_id($hl7);
$direction = ($lab_id > 0 && mllp_has_placer_order($hl7)) ? 'B' : 'R';
$result = receive_hl7_results($hl7, $matchreq, $lab_id, $direction, false);
```

- **Direction `B` (Bidirectional):** Uses `intval(OBR-2)` directly as `procedure_order_id` for exact order matching. No `control_id` lookup needed.
- **Direction `R` (Results-only):** Legacy mode for unknown senders. Uses control_id matching (may create duplicate orders).

This is backward-compatible: unknown senders still use `direction='R'` and `lab_id=0`.

### Per-OBX Routing for Multi-Test Orders (`rhl7BuildBidiSeqMap`)

SENAITE sends **one OBR** with all observations regardless of which ordered test they belong to. For multi-test orders (e.g., order with CBC + CRP + SPEP), OpenEMR must route each OBX to the correct `procedure_order_seq`.

The `rhl7BuildBidiSeqMap()` function builds a LOINC-code-to-seq map using the `procedure_type` hierarchy:

```php
function rhl7BuildBidiSeqMap($order_id, $lab_id) {
    $map = array();
    // For each ordered test (procedure_order_code):
    //   1. Map the test's own code to its seq
    //   2. Look up the test in procedure_type (type='ord')
    //   3. Find all child result types (type='res' with parent=ord)
    //   4. Map each child result code to the parent test's seq
    return $map;
}
```

Example map for an order with CBC (seq=3), CRP (seq=1), SPEP (seq=2):

```
Result Code     -> Seq  (Parent Test)
1988-5 (CRP)    -> 1    (CRP)
13978-2 (SPEP)  -> 2    (SPEP)
6690-2 (WBC)    -> 3    (CBC)
789-8 (RBC)     -> 3    (CBC)
718-7 (Hgb)     -> 3    (CBC)
4544-3 (Hct)    -> 3    (CBC)
777-3 (PLT)     -> 3    (CBC)
785-6 (MCH)     -> 3    (CBC)
786-4 (MCHC)    -> 3    (CBC)
787-2 (MCV)     -> 3    (CBC)
788-0 (RDW)     -> 3    (CBC)
```

During OBX processing, each result is routed to the correct report entry:

```php
if (!empty($bidi_seq_map) && isset($bidi_seq_map[$result_code])) {
    $target_seq = $bidi_seq_map[$result_code];
    // Find or create a report entry for this seq in $amain[]
    // Route this OBX result to that report entry
}
```

This creates separate `procedure_report` rows per seq, each with the correct `procedure_result` rows.

### Order Status Update

When results arrive, `procedure_order.order_status` is updated:

| Report Status | Order Status Set |
|---------------|-----------------|
| `final` | `complete` |
| `prelim`, `correct`, `review` | `reported` |

A guard prevents a preliminary result from downgrading a previously completed order:

```sql
UPDATE procedure_order SET order_status = ?
WHERE procedure_order_id = ? AND order_status NOT IN ('complete')
```

---

## Docker Volumes & Persistent Storage

### OIE Container Mounts

| Type | Source | Container Path | Purpose |
|------|--------|---------------|---------|
| **volume** | `healthcare_setup_oie_appdata` | `/opt/engine/appdata` | Watermark + stop flag files |
| volume | `healthcare_setup_hl7_orders` | `/var/openemr/hl7_orders/di_outbound` | HL7 order files |
| volume | `healthcare_setup_hl7_results` | `/var/openemr/hl7_results/di_incoming` | HL7 result files |
| bind | `oie/custom-extensions` | `/opt/engine/custom-extensions` | Custom OIE extensions |
| bind | `oie/custom-lib` | `/opt/engine/custom-lib` | Custom Java libraries |
| bind | `oie-extensions/fhir` | `/opt/engine/extensions/fhir` | FHIR extension |
| bind | `ecw_private_key.pem` | `/opt/engine/conf/ecw_private_key.pem` | eCW encryption key |

### Files on `oie_appdata` Volume

| File | Content | Purpose |
|------|---------|---------|
| `senaite_dr_watermark.txt` | ISO 8601 timestamp in Cayman TZ (e.g., `2026-06-24T03:53:51-05:00`) | Last poll timestamp for incremental fetching |
| `senaite_dr_stop.txt` | `true` or `false` | File-based pause/resume fallback (primary method uses `globalMap` via control channel) |

These files survive OIE container restarts because they are on a Docker named volume.

---

## Deployment Guide

### Prerequisites

- OIE (Open Integration Engine) v4.5.2 running in Docker
- OpenEMR running in Docker on the same network
- SENAITE LIMS accessible at `https://lab.doctorsexpress.ky`
- Port 6661 exposed on the OpenEMR container for MLLP
- Docker volume `healthcare_setup_oie_appdata` mounted at `/opt/engine/appdata`

### Initial Deployment

#### Step 1: Import Both Channels to OIE

Both the poller channel and the control channel must be deployed via the OIE REST API. The SSLCtxBuilder fix must be applied to the poller before import.

```bash
# 1. Login to OIE API
curl -s -k -c /tmp/oie_cookies.txt \
  -X POST "https://localhost:8443/api/users/_login" \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d "username=admin&password=admin"

# 2. Apply the SSLCtxBuilder fix to the poller XML
python3 << 'PYEOF'
import xml.etree.ElementTree as ET

tree = ET.parse("CH-SENAITE_DiagnosticReport_Poller.xml")
script = tree.getroot().find('.//sourceConnector/properties/script')
script.text = script.text.replace('SSLCtxBuilder.create()', 'new SSLCtxBuilder()')
tree.write("/tmp/ch_senaite_dr_poller_fixed.xml", xml_declaration=True, encoding='UTF-8')
PYEOF

# 3. Import the poller channel
#    CRITICAL: Use --data-binary, NOT -d (which strips newlines!)
curl -s -k -b /tmp/oie_cookies.txt \
  -X POST "https://localhost:8443/api/channels" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  --data-binary @/tmp/ch_senaite_dr_poller_fixed.xml

# 4. Import the control channel
curl -s -k -b /tmp/oie_cookies.txt \
  -X POST "https://localhost:8443/api/channels" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  --data-binary @SENAITE_DR_Control.xml

# 5. Restart OIE to deploy both channels
docker restart oie
```

#### Step 2: Start the MLLP Listener in OpenEMR

```bash
docker exec -d development-easy-openemr-1 \
  php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
```

#### Step 3: Verify

```bash
# Check OIE logs for polling activity
docker logs oie --tail 30 2>&1 | grep "SENAITE-DR"

# Check control channel is responding
curl http://localhost:4080/senaite-dr-control/?action=status

# Check watermark file
docker exec oie cat /opt/engine/appdata/senaite_dr_watermark.txt

# Check MLLP listener is running
docker exec development-easy-openemr-1 pgrep -f mllp_listener.php
```

### Updating the Channel Script

When making changes to the channel script:

1. Edit `CH-SENAITE_DiagnosticReport_Poller.xml`
2. Delete the existing channel from OIE: `curl -sk -X DELETE 'https://localhost:8443/api/channels/ch-senaite-dr-poller-v3' -H 'X-Requested-With: OpenEMR' -u admin:admin`
3. Copy the updated XML into the container: `docker cp CH-SENAITE_DiagnosticReport_Poller.xml oie:/tmp/ch_dr_v3.xml`
4. Import with `--data-binary`: `docker exec oie curl -sk -X POST 'https://localhost:8443/api/channels' --data-binary @/tmp/ch_dr_v3.xml -H 'X-Requested-With: OpenEMR' -H 'Content-Type: application/xml' -u admin:admin`
5. Restart OIE: `docker restart oie`

**CRITICAL:** Always use `--data-binary` with curl, NEVER `-d`. The `-d` flag strips newlines from the file content, which turns the entire JavaScript into a single line. This causes a StAX XML serialization failure where the channel appears "started" but never actually runs.

### SSLCtxBuilder Fix

The source XML file uses `SSLCtxBuilder.create()` for HTTPS calls, but OIE requires `new SSLCtxBuilder()`. The Python injection script automatically applies this fix:

```python
script_text = script_text.replace('SSLCtxBuilder.create()', 'new SSLCtxBuilder()')
```

### OpenEMR Database Requirements

For structured results to route correctly, the following must exist in the OpenEMR database:

1. **`procedure_providers`** - A row with `name` = `SENAITE LIMS (NARALabs)` matching MSH-4 in the ORU message
2. **`procedure_type`** - Parent-child hierarchy:
   - `type='ord'` rows for each orderable test (e.g., CBC, CRP, SPEP) with `lab_id` pointing to the SENAITE provider
   - `type='res'` rows for each result under the parent test, with LOINC `procedure_code` matching the OBX-3 codes from SENAITE

---

## Operations Guide

### Checking Channel Status

```bash
# Via control channel (quickest, no auth needed)
curl http://localhost:4080/senaite-dr-control/?action=status

# Via Docker logs (look for latest POLL #)
docker logs oie --tail 50 2>&1 | grep "SENAITE-DR"

# Via mirth.log inside container
docker exec oie grep "SENAITE-DR" /opt/engine/logs/mirth.log | tail -20
```

### Reading Poll Summaries

After each poll that finds reports, a summary is logged:

```
[SENAITE-DR] ======================== POLL #1 SUMMARY ========================
[SENAITE-DR]  Total DiagnosticReports from SENAITE : 3
[SENAITE-DR]  ---
[SENAITE-DR]  ORU^R01 Sent (ACK=AA)               : 2
[SENAITE-DR]  ORU^R01 Failed (ACK=AE/AR/DOWN)      : 0
[SENAITE-DR]  MDM^T02 Sent (ACK=AA)                : 2
[SENAITE-DR]  MDM^T02 Failed (ACK=AE/AR/DOWN)      : 0
[SENAITE-DR]  ---
[SENAITE-DR]  Skipped - no patient reference       : 1
[SENAITE-DR]  Skipped - patient resolve failed     : 0
[SENAITE-DR]  Skipped - report fetch failed        : 0
[SENAITE-DR]  Skipped - no PDF attachment          : 0
[SENAITE-DR]  ---
[SENAITE-DR]  Patients with reports sent:
[SENAITE-DR]    1. P000019 (Adrees, Ahmed)
[SENAITE-DR]    2. P000020 (Hameed, Rizwan)
[SENAITE-DR]  Watermark timestamp                 : 2026-07-03T08:55:00-05:00
[SENAITE-DR] ================================================================
```

### Per-Report Log Details

For each DiagnosticReport with a patient:

```
[SENAITE-DR]   REPORT 1/3
[SENAITE-DR]   SENAITE ID : DR-001234
[SENAITE-DR]   Status     : final
[SENAITE-DR]   Patient Ref: Patient/abc-def-123
[SENAITE-DR]   Updated    : 2026-07-03T08:55:00-05:00
[SENAITE-DR]   Patient    : Adrees, Ahmed (PID=P000019)
[SENAITE-DR]   Placer Order: 0035
[SENAITE-DR]   Observations: 9 fetched
[SENAITE-DR]   ORU^R01    : ctrl=SENAITE_ORU_20260703135500_4821 | 12 segments, 1024 bytes
[SENAITE-DR]   ORU MLLP   : ACK=AA (accepted)
[SENAITE-DR]   PDF        : 49 KB (67924 base64 chars, source: download)
[SENAITE-DR]   MDM^T02    : ctrl=SENAITE_DR_20260703135501_4822 | doc=DR_DR-001234 | HL7 size=68432 bytes
[SENAITE-DR]   MDM MLLP   : ACK=AA (accepted)
```

### Resetting the Watermark

To re-process all reports (e.g., after fixing a bug):

```bash
# Delete the watermark file (next poll will look back 24h)
docker exec oie rm /opt/engine/appdata/senaite_dr_watermark.txt

# Or set a specific timestamp
docker exec oie sh -c 'echo "2026-06-01T00:00:00Z" > /opt/engine/appdata/senaite_dr_watermark.txt'
```

### Checking Structured Results in OpenEMR

After successful ORU delivery, structured results appear in OpenEMR under:
- **Patient Chart -> Procedures -> Results** (via `single_order_results.inc.php`)
- Each ordered test shows its results with: value, units, reference range, abnormal flag
- Order status is updated to `complete` (final) or `reported` (preliminary)

### Checking Documents in OpenEMR

After successful MDM delivery, documents appear in OpenEMR under:
- **Patient Chart -> Documents -> SENAITE Diagnostic Reports**
- Category: `SENAITE Diagnostic Reports`
- Filename: `{timestamp}.pdf` (e.g., `20260703135501.pdf`)

---

## Troubleshooting

### Channel STARTED but no poll logs

**Cause:** Script has no newlines (all on one line) due to `curl -d` stripping them, causing StAX XML serialization failure.

**Fix:** Delete the channel and re-import using `--data-binary`:
```bash
# Delete the corrupted channel
docker exec oie curl -sk -X DELETE 'https://localhost:8443/api/channels/ch-senaite-dr-poller-v3' \
  -H 'X-Requested-With: OpenEMR' -u admin:admin

# Copy and re-import with --data-binary
docker cp CH-SENAITE_DiagnosticReport_Poller.xml oie:/tmp/ch_dr_v3.xml
docker exec oie curl -sk -X POST 'https://localhost:8443/api/channels' \
  --data-binary @/tmp/ch_dr_v3.xml \
  -H 'X-Requested-With: OpenEMR' -H 'Content-Type: application/xml' -u admin:admin

# Restart OIE
docker restart oie
```

### "No new DiagnosticReports found" on every poll

**Cause:** Watermark is set to a future timestamp, or SENAITE has no reports after that time.

**Fix:** Check and reset the watermark:
```bash
docker exec oie cat /opt/engine/appdata/senaite_dr_watermark.txt
docker exec oie rm /opt/engine/appdata/senaite_dr_watermark.txt
```

### "First run ever" on every restart

**Cause:** Watermark file is not on a persistent volume, or save failed.

**Fix:** Verify the Docker volume mount:
```bash
docker inspect oie --format='{{range .Mounts}}{{.Destination}} -> {{.Source}}{{"\n"}}{{end}}' | grep appdata
```

### MLLP result = UNKNOWN or DOWN

**Cause:** OpenEMR MLLP listener is not running.

**Fix:**
```bash
# Check if listener is running
docker exec development-easy-openemr-1 pgrep -f mllp_listener.php

# Start it
docker exec -d development-easy-openemr-1 \
  php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
```

### ACK=AE with "Undefined array key authUserID"

**Cause:** MLLP listener running without session setup.

**Fix:** Ensure `mllp_listener.php` has the session setup near the top:
```php
if (empty($_SESSION['authUserID'])) {
    $_SESSION['authUserID'] = 1;
    $_SESSION['authUser'] = 'admin';
    $_SESSION['authProvider'] = 'Default';
}
```

### OIE restarts during redeploy

**Cause:** OIE sometimes crashes during `_redeployAll` API call (NullPointerException in DonkeyEngineController).

**Fix:** Just wait 60-70 seconds for OIE to restart. The channel auto-deploys on startup since `initialState=STARTED`.

### Document received but shows "not present at expected location" in OpenEMR

**Cause:** MLLP listener created the patient document directory as `root:root` with `0700` permissions. Apache can't read it.

**Fix (immediate):**
```bash
# Fix ownership for specific patient directory (e.g., patient 34)
docker exec development-easy-openemr-1 chown -R apache:apache \
  /var/www/localhost/htdocs/openemr/sites/default/documents/34/

# Fix all root-owned patient directories at once
docker exec development-easy-openemr-1 sh -c \
  'find /var/www/localhost/htdocs/openemr/sites/default/documents/ -user root -type d -exec chown apache:apache {} \;'
```

**Fix (permanent):** The `Document.class.php` fix auto-corrects ownership when running as root. Ensure the latest code is deployed and restart the MLLP listener.

### New report published but poller says "No new DiagnosticReports found"

**Cause:** Timezone mismatch between watermark and SENAITE timestamps. SENAITE does naive string comparison on `_lastUpdated`.

**Fix:** Ensure watermark uses Cayman timezone (`-05:00`), not UTC (`Z`). Delete the watermark file to reset:
```bash
docker exec oie rm /opt/engine/appdata/senaite_dr_watermark.txt
```

### Control channel returns empty response or 302

**Cause:** OIE redirects URLs without a trailing slash. `/senaite-dr-control?action=stop` redirects to `/senaite-dr-control/?action=stop`.

**Fix:** Always include the trailing slash before the query string, or use `curl -L` to follow redirects:
```bash
# With trailing slash (recommended)
curl http://localhost:4080/senaite-dr-control/?action=stop

# Or follow redirects
curl -L http://localhost:4080/senaite-dr-control?action=stop
```

### Control channel shows STARTED but port 4080 not responding

**Cause:** The channel XML was corrupted during import (204 No Content on GET). This happens when the channel entry exists in OIE's registry but the XML content is empty.

**Fix:** Delete and re-import:
```bash
# Delete the corrupted channel
curl -s -k -b /tmp/oie_cookies.txt \
  -X DELETE "https://localhost:8443/api/channels/senaite-dr-control-v1" \
  -H "X-Requested-With: XMLHttpRequest"

# Re-import with --data-binary
curl -s -k -b /tmp/oie_cookies.txt \
  -X POST "https://localhost:8443/api/channels" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  --data-binary @SENAITE_DR_Control.xml

# Restart OIE
docker restart oie
```

### Channel stops polling after a while

**Cause:** Thread interrupted or OIE scheduler issue.

**Fix:** Check logs for "POLLER STOPPED" message. Restart OIE if needed:
```bash
docker restart oie
```

### Structured results all going to wrong test (seq=1)

**Cause:** SENAITE sends one OBR with all observations. Without the per-OBX routing map, all results fall back to the first ordered test (seq=1).

**Fix:** Ensure the `rhl7BuildBidiSeqMap()` function exists in `receive_hl7_results.inc.php` and that the `procedure_type` table has the correct parent-child hierarchy (ord -> res) for all SENAITE tests.

### Units truncated (e.g., `x10` instead of `x10^3/uL`)

**Cause:** The `^` character in units like `x10^3/uL` is interpreted as an HL7 component separator, truncating the field.

**Fix:** The `escapeHL7()` function in the channel's `buildORU()` converts `^` to `\S\` before embedding in OBX. The PHP `rhl7Text()` function converts `\S\` back to `^` when storing. Ensure the channel has the latest `escapeHL7()` function deployed.

### Reported date shows `0000-00-00 00:00`

**Cause:** OBR-22 (Results Rpt/Status Chng Date/Time) was empty in the ORU message. OpenEMR reads `date_report` from OBR-22.

**Fix:** The `buildORU()` function now places the timestamp at both OBR-7 (Observation Date/Time) and OBR-22 (Results Report Date/Time). Ensure the channel has the latest `buildORU()` deployed.

---

## Known Issues & Fixes Applied

### 1. curl -d Strips Newlines / StAX Serialization Failure (CRITICAL)

- **Issue:** `curl -d @file` strips carriage returns and newlines from the file content
- **Impact:** The 32K+ JavaScript source is stored as a single line in Mirth's database. Mirth's `ObjectXMLSerializer` fails with a StAX error (`XMLStreamReader not in START_DOCUMENT or START_ELEMENT state`) when trying to deserialize it back.
- **Symptom:** Channel shows STARTED in status API (stale cache) but JavaScript Reader thread never executes. GET on the channel returns HTTP 204 (empty) instead of XML. Zero poll logs.
- **Fix:** Always use `--data-binary @file` for POST/PUT requests to preserve newlines

### 2. SSLCtxBuilder.create() Not Available in OIE

- **Issue:** OIE's bundled Apache HttpClient doesn't have the static `create()` method
- **Fix:** Replace with `new SSLCtxBuilder()` (done automatically by the Python injection script)

### 3. Watermark Never Saved (maxTs > lastTs comparison)

- **Issue:** SENAITE timestamps (e.g., `2026-06-23T05:14`) were lexicographically less than the 24h-ago default (e.g., `2026-06-23T08:20:37Z`), so `maxTs > lastTs` never passed
- **Fix:** Always save current time (`new Date()`) as watermark instead of tracking `maxTs`

### 4. authUserID Undefined in MLLP Listener

- **Issue:** PHP CLI daemon has no web session; downstream code expects `$_SESSION['authUserID']`
- **Fix:** Added session variable initialization at the top of `mllp_listener.php`

### 5. configurationMap Cached at Deploy Time

- **Issue:** `configurationMap.get()` in OIE JavaScript returns values from deploy-time cache, not live values
- **Impact:** Cannot use configurationMap for live stop/resume without redeploying
- **Fix:** Use `globalMap` instead, set by a dedicated control channel (`SENAITE_DR_Control`) that runs inside the same OIE JVM

### 6. globalMap Has No REST API Endpoint

- **Issue:** `globalMap` is in-memory only and has no external REST API endpoint (404 on `/api/server/globalMap`)
- **Impact:** Cannot set/read `globalMap` values directly from outside OIE
- **Fix:** Use a control channel (`SENAITE_DR_Control`) as an HTTP listener on port 4080 that sets `globalMap` from inside the JVM. External callers hit `http://localhost:4080/senaite-dr-control/?action=stop|start|status`. File-based flag retained as a fallback for `docker exec` scenarios

### 7. Timezone Mismatch with SENAITE `_lastUpdated` Filter

- **Issue:** SENAITE FHIR R5 timestamps use Cayman timezone (`-05:00`), but the watermark originally used UTC (`Z`). SENAITE's `_lastUpdated=gt{value}` filter does a naive string comparison -- it does NOT normalize timezones before comparing.
- **Impact:** Reports were missed or re-fetched because `05:55:03-05:00` string-compares differently than `10:55:03Z` even though they represent the same moment.
- **Fix:** Changed watermark format to use `America/Cayman` timezone so both sides use the same `-05:00` offset format.

### 8. `_include=Observation:result` Inflating Report Counts

- **Issue:** The FHIR search URL included `_include=Observation:result`, which caused SENAITE to return all referenced Observation resources alongside DiagnosticReports in the bundle.
- **Impact:** `bundle.entry.length` showed 15 entries when only 3 were DiagnosticReports (the rest were Observations). The Observations were counted as "skipped - no patient reference" since they lack `subject.reference`.
- **Fix:** Removed `_include=Observation:result` from the search URL (the poller never uses Observation data). Also added a `resourceType === 'DiagnosticReport'` filter as a safety net.

### 9. Document Directory Ownership When MLLP Creates Dirs as Root

- **Issue:** The MLLP listener runs as `root` inside the Docker container. When `Document::createDocument` creates a new patient document directory via `mkdir()`, it's owned by `root:root` with `0700` permissions. Apache (running as user `apache`) can't read the directory.
- **Impact:** Documents are stored on disk and the database record exists, but OpenEMR shows "The requested document is not present at the expected location" when trying to view them.
- **Fix:** Added ownership correction in `Document.class.php` -- after `mkdir()`, if running as root, the directory ownership is set to match the web server user (determined from the parent `documents/` directory).

### 10. MLLP Listener Not Auto-Started

- **Issue:** The PHP MLLP listener daemon must be manually started after every OpenEMR container restart
- **Impact:** Documents sent by the poller get `MLLP result=DOWN` until listener is started
- **Fix (Dev):** Manual `docker exec -d` command
- **Fix (Production):** Add to OpenEMR container entrypoint script or use a process supervisor

### 11. ORU Results All Routed to First Ordered Test (seq=1)

- **Issue:** SENAITE sends one OBR with a generic code (`30954-2`) containing all observations. The existing fallback in `receive_hl7_results.inc.php` routed all OBX results to the first ordered test's seq.
- **Impact:** For multi-test orders (e.g., CBC + CRP + SPEP), all results appeared under the first test. The other tests showed empty results.
- **Fix:** Added `rhl7BuildBidiSeqMap()` function that builds a LOINC-code-to-seq map using the `procedure_type` parent-child hierarchy. During OBX processing, each result is routed to the correct report entry based on which ordered test it belongs to. Creates separate `procedure_report` entries per seq dynamically.

### 12. Unit Truncation (`x10^3/uL` -> `x10`)

- **Issue:** Lab units containing `^` (e.g., `x10^3/uL` for WBC count) were truncated because `^` is the HL7 component separator.
- **Impact:** Units displayed as `x10` instead of `x10^3/uL` in OpenEMR's results screen.
- **Fix:** Added `escapeHL7()` function to the channel's `buildORU()` that converts `^` to `\S\`, `|` to `\F\`, and `\` to `\E\` in OBX value, unit, and range fields. OpenEMR's `rhl7Text()` already reverses these escapes (`\S\` -> `^`).

### 13. Reported Date Shows `0000-00-00 00:00`

- **Issue:** OBR-22 (Results Rpt/Status Chng Date/Time) was empty in the ORU message. OpenEMR reads `date_report` from `$a[22]` (OBR field index 22).
- **Impact:** The "Reported" column in the results screen showed `0000-00-00 00:00`.
- **Fix:** Updated `buildORU()` to place the `now` timestamp at both OBR-7 (Observation Date/Time) and OBR-22 (Results Report Date/Time).

### 14. Lab ID Mismatch in MLLP Dispatch (lab_id=0)

- **Issue:** The MLLP listener called `receive_hl7_results()` with `lab_id=0` and `direction='R'`. Since SENAITE orders were created with a specific `lab_id` (e.g., 3), the order matching query `WHERE lab_id = 0 AND control_id = ?` never found the existing order. A duplicate order was created instead.
- **Fix:** Added `mllp_resolve_lab_id()` to resolve the sending lab from MSH-4 (Sending Facility), and `mllp_has_placer_order()` to detect if OBR-2 contains a valid placer order number. When both conditions are met, uses `direction='B'` (bidirectional) which matches orders by `procedure_order_id` directly.

---

## Production Deployment Checklist

For devops (Umer) to set up on the production/dev server:

1. **Docker Compose:**
   - Ensure OIE container has volume mount: `oie_appdata:/opt/engine/appdata`
   - Ensure port `4080` is exposed on the OIE container (for the control channel)
   - Ensure OpenEMR container exposes port 6661 for MLLP
   - Ensure OIE can reach `lab.doctorsexpress.ky` on port 443

2. **Channel Deployment:**
   - Import BOTH channel XMLs via OIE API using `--data-binary`:
     - `CH-SENAITE_DiagnosticReport_Poller.xml` (with SSLCtxBuilder fix applied)
     - `SENAITE_DR_Control.xml`
   - Verify channel IDs: `ch-senaite-dr-poller-v3` and `senaite-dr-control-v1`
   - Restart OIE to deploy

3. **MLLP Listener:**
   - Start `mllp_listener.php` inside OpenEMR container
   - Add to container entrypoint for auto-start on restart

4. **OpenEMR Database:**
   - Navigate to `https://<openemr-host>/sql_patch.php` to apply the database migration
   - This creates: SENAITE procedure provider, all procedure types, `SENAITE Diagnostic Reports` document category, and `lims_push_provider_id` global
   - The patch is idempotent (safe to run multiple times)
   - Verify `procedure_providers.name` matches `SENAITE LIMS (NARALabs)` (must match MSH-4 in ORU messages)
   - Verify `procedure_type` hierarchy: each orderable test (`type='ord'`) has child result types (`type='res'`) with correct LOINC codes

5. **Verification:**
   - Check OIE logs for `[SENAITE-DR] POLL #1` messages
   - Check control channel is responding: `curl http://OIE_HOST:4080/senaite-dr-control/?action=status`
   - Test stop/resume: `curl http://OIE_HOST:4080/senaite-dr-control/?action=stop` then `?action=start`
   - Check watermark file is being written
   - Submit a test lab order, finalize in SENAITE, and verify:
     - Structured results appear in OpenEMR (Procedures -> Results) with correct values, units, and test routing
     - PDF document appears under patient chart (Documents -> SENAITE Diagnostic Reports)
     - Order status updated to `complete`

6. **Monitoring:**
   - Monitor OIE logs for `SENAITE-DR` entries
   - Watch for `ACK=AE` or `DOWN` patterns indicating delivery failures
   - Check watermark timestamp is advancing (not stuck)
   - Check polling status: `curl http://OIE_HOST:4080/senaite-dr-control/?action=status`

---

*Last Updated: 2026-07-03*
*Poller Channel Version: v3 (ch-senaite-dr-poller-v3)*
*Control Channel Version: v1 (senaite-dr-control-v1)*
