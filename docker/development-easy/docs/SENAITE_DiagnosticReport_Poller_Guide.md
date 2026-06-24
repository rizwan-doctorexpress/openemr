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
10. [MDM^T02 HL7 Message Construction](#mdmt02-hl7-message-construction)
11. [MLLP Delivery to OpenEMR](#mllp-delivery-to-openemr)
12. [Docker Volumes & Persistent Storage](#docker-volumes--persistent-storage)
13. [Deployment Guide](#deployment-guide)
14. [Operations Guide](#operations-guide)
15. [Troubleshooting](#troubleshooting)
16. [Known Issues & Fixes Applied](#known-issues--fixes-applied)

---

## Overview

The **SENAITE DiagnosticReport Poller** is an OIE (Open Integration Engine v4.5.2) channel that automatically retrieves finalized lab diagnostic reports from SENAITE LIMS, converts them into HL7 MDM^T02 messages with embedded PDF attachments, and delivers them to OpenEMR via MLLP protocol.

**Channel Details:**
- **Channel Name:** `CH-SENAITE_DiagnosticReport_Poller`
- **Channel ID (OIE):** `15926a7a-aaa8-4c08-b62d-8647caec25b6`
- **Channel ID (Source XML):** `ch-senaite-dr-poller-v2`
- **Type:** JavaScript Reader (Source Connector)
- **Destination:** Unused (all work done in source script)
- **Initial State:** STARTED (auto-starts on OIE boot)

**What It Does (Summary):**
1. Polls SENAITE LIMS FHIR R5 API every 60 seconds for new/updated DiagnosticReports
2. Filters reports to only process those with a patient reference
3. Resolves patient details (PID, name) from SENAITE
4. Downloads the PDF attachment from each report
5. Builds an HL7 MDM^T02 message with the PDF embedded as Base64 in OBX segment
6. Sends the HL7 message via MLLP to OpenEMR's MLLP listener on port 6661
7. OpenEMR stores the PDF as a document under the matched patient's chart

---

## Architecture & Data Flow

```
+------------------+        FHIR R5 / HTTPS         +------------------+
|                  | <-----------------------------> |                  |
|   SENAITE LIMS   |   GET DiagnosticReport          |   OIE Channel    |
|   (Lab System)   |   GET Patient/{uuid}            | (DR Poller)      |
|                  |   GET PDF attachment             |                  |
+------------------+                                 +--------+---------+
                                                              |
                                                     MDM^T02 HL7 via MLLP
                                                     (port 6661)
                                                              |
                                                     +--------v---------+
                                                     |                  |
                                                     |    OpenEMR       |
                                                     | (MLLP Listener)  |
                                                     |                  |
                                                     | Stores PDF as    |
                                                     | patient document |
                                                     +------------------+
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

### 1. OIE Channel (Source)
- **File:** `CH-SENAITE_DiagnosticReport_Poller.xml`
- **Location:** `/Users/apple/Desktop/Archive 4/healthcare_setup/oie/channels/`
- **Deployed to OIE via REST API**

### 2. MLLP Listener (Destination)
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

### 3. SENAITE LIMS (External)
- **URL:** `https://lab.doctorsexpress.ky`
- **FHIR R5 Endpoint:** `https://lab.doctorsexpress.ky/@@FHIR/r5`
- **Auth:** Basic Authentication (`admin:xT4nFHQqR91yfQgd`)

### 4. Persistent Storage Files (on OIE Docker volume)
- **Watermark file:** `/opt/engine/appdata/senaite_dr_watermark.txt`
- **Stop flag file:** `/opt/engine/appdata/senaite_dr_stop.txt`
- **Docker volume:** `healthcare_setup_oie_appdata` -> `/opt/engine/appdata`

---

## Channel Script Deep Dive

The entire channel logic runs inside the **JavaScript Reader source connector**. There is no transformer or destination processing -- everything is self-contained in the source script.

### Script Structure

```
1.  Configuration constants (URLs, credentials, ports, file paths)
2.  Helper functions:
    - saveWatermark(ts) / loadWatermark()     -- watermark persistence
    - isPaused()                               -- stop/resume flag check
    - isInterrupted()                          -- thread interrupt check
    - sleepChunked(totalMs)                    -- interruptible sleep
    - httpsGet(url, user, pass)               -- HTTPS GET returning string body
    - httpsGetBytes(url, user, pass)           -- HTTPS GET returning byte array
    - sendMLLP(host, port, hl7)               -- raw MLLP sender
    - resolvePatient(patientRef)              -- FHIR Patient lookup with cache
    - buildMDM(pid, lastName, firstName, ...)  -- HL7 MDM^T02 builder
3.  Startup banner (logs target, MLLP, interval)
4.  Main while() loop:
    - Check isPaused() -> skip if paused
    - Load watermark (memory -> file -> 24h fallback)
    - FHIR search for DiagnosticReports since watermark
    - For each report: resolve patient, fetch PDF, build MDM, send MLLP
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
| `STOP_FLAG_FILE` | `/opt/engine/appdata/senaite_dr_stop.txt` | Stop/resume flag file |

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
    |   +-- No results? -> log, sleep, continue
    |   +-- For each report:
    |   |   +-- Log report details (ID, status, patient ref)
    |   |   +-- Skip if no patient reference
    |   |   +-- Resolve patient (FHIR Patient/{uuid})
    |   |   +-- Fetch full DiagnosticReport for PDF
    |   |   +-- Extract PDF (inline base64 or download URL)
    |   |   +-- Build MDM^T02 HL7 message
    |   |   +-- Send via MLLP to OpenEMR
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
var nowIso = new SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss'Z'").format(new Date());
globalChannelMap.put('senaite_dr_lastTs', nowIso);  // in-memory
saveWatermark(nowIso);                                // file
```

**Important:** We always save the current time as the watermark, NOT the `meta.lastUpdated` from the reports. This avoids issues where SENAITE timestamps might be earlier than the default watermark (e.g., timezone differences).

### Watermark File Location

```
Container path: /opt/engine/appdata/senaite_dr_watermark.txt
Docker volume:  healthcare_setup_oie_appdata
Content:        Single line, ISO 8601 timestamp
Example:        2026-06-24T08:53:51Z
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

The channel can be paused and resumed **live** (without restarting OIE) using a file-based flag.

### How It Works

A file at `/opt/engine/appdata/senaite_dr_stop.txt` is checked on every loop iteration:

```javascript
function isPaused() {
    var f = new java.io.File('/opt/engine/appdata/senaite_dr_stop.txt');
    if (!f.exists()) return false;
    var line = readLine(f);
    if (line.trim() === 'true') return true;
    return false;
}
```

- If the file contains `true` -> channel is PAUSED (logs "PAUSED by SENAITE_DR_STOP flag")
- If the file contains `false` or doesn't exist -> channel polls normally
- When transitioning from paused to running, it logs "RESUMED - polling again"
- The flag is also checked mid-poll (inside the report processing loop) for fast response

### Stop Commands

```bash
# STOP polling (takes effect within ~60 seconds on next loop check)
docker exec oie sh -c 'echo "true" > /opt/engine/appdata/senaite_dr_stop.txt'

# RESUME polling
docker exec oie sh -c 'echo "false" > /opt/engine/appdata/senaite_dr_stop.txt'

# Check current state
docker exec oie cat /opt/engine/appdata/senaite_dr_stop.txt
```

### Alternative: Channel Stop/Start via OIE REST API

You can also fully stop/start the channel via the OIE REST API. This works from any machine that can reach the OIE API port (8443):

```bash
# Step 1: Login to OIE API
curl -s -k -c /tmp/oie_cookies.txt \
  -X POST "https://OIE_HOST:8443/api/users/_login" \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d "username=admin&password=admin"

# Step 2a: STOP the channel
curl -s -k -b /tmp/oie_cookies.txt \
  -X POST "https://OIE_HOST:8443/api/channels/15926a7a-aaa8-4c08-b62d-8647caec25b6/_stop" \
  -H "X-Requested-With: XMLHttpRequest"

# Step 2b: START the channel
curl -s -k -b /tmp/oie_cookies.txt \
  -X POST "https://OIE_HOST:8443/api/channels/15926a7a-aaa8-4c08-b62d-8647caec25b6/_start" \
  -H "X-Requested-With: XMLHttpRequest"

# Check channel status
curl -s -k -b /tmp/oie_cookies.txt \
  "https://OIE_HOST:8443/api/channels/15926a7a-aaa8-4c08-b62d-8647caec25b6/status" \
  -H "X-Requested-With: XMLHttpRequest"
```

**Note:** Replace `OIE_HOST` with the actual hostname/IP (e.g., `localhost` for local dev, or the server IP for remote).

### Difference Between File Flag and API Stop

| Feature | File Flag (`senaite_dr_stop.txt`) | API Stop/Start |
|---------|----------------------------------|----------------|
| Channel state | STARTED (but not polling) | STOPPED |
| Resume time | Within 60 seconds | Immediate on start |
| Watermark | Preserved | Preserved (on persistent volume) |
| Requires | Docker exec / shared volume | OIE API access (port 8443) |
| OIE restart | Flag survives (on volume) | Channel auto-starts (`initialState=STARTED`) |

---

## FHIR R5 Endpoints & API Calls

### 1. Search DiagnosticReports

```
GET https://lab.doctorsexpress.ky/@@FHIR/r5/DiagnosticReport
    ?_lastUpdated=gt{watermark_timestamp}
    &_summary=true
    &_include=Observation:result

Headers:
  Authorization: Basic {base64(admin:xT4nFHQqR91yfQgd)}
  Accept: application/fhir+json
```

**Response:** FHIR Bundle containing DiagnosticReport resources.

Each DiagnosticReport has:
- `id` - SENAITE internal ID
- `status` - `registered`, `preliminary`, `final`, etc.
- `subject.reference` - `Patient/{uuid}` (may be missing for unassigned reports)
- `meta.lastUpdated` - last modification timestamp
- `presentedForm[]` - PDF attachments (inline base64 or download URL)

### 2. Fetch Full DiagnosticReport (for PDF)

```
GET https://lab.doctorsexpress.ky/@@FHIR/r5/DiagnosticReport/{id}

Headers:
  Authorization: Basic {base64(admin:xT4nFHQqR91yfQgd)}
  Accept: application/fhir+json
```

**Response:** Full DiagnosticReport with `presentedForm` containing the PDF.

### 3. Resolve Patient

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
3. For MDM^T02: extracts the PDF from OBX, creates a document in OpenEMR
4. Returns an HL7 ACK (AA on success, AE on error)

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
| `senaite_dr_watermark.txt` | ISO 8601 timestamp (e.g., `2026-06-24T08:53:51Z`) | Last poll timestamp for incremental fetching |
| `senaite_dr_stop.txt` | `true` or `false` | Live pause/resume control flag |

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

#### Step 1: Import the Channel to OIE

The channel must be deployed via the OIE REST API. A Python script is used to inject the source script into the OIE channel XML template.

```bash
# 1. Login to OIE API
curl -s -k -c /tmp/oie_cookies.txt \
  -X POST "https://localhost:8443/api/users/_login" \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d "username=admin&password=admin"

# 2. Fetch the current channel (if it exists) as a base template
curl -s -k -b /tmp/oie_cookies.txt \
  "https://localhost:8443/api/channels/15926a7a-aaa8-4c08-b62d-8647caec25b6" \
  -H "X-Requested-With: XMLHttpRequest" \
  -o /tmp/channel_from_oie.xml

# 3. Run Python to inject the script
python3 << 'PYEOF'
import xml.etree.ElementTree as ET

src = ET.parse("CH-SENAITE_DiagnosticReport_Poller.xml")
script_text = src.getroot().find('.//sourceConnector/properties/script').text
script_text = script_text.replace('SSLCtxBuilder.create()', 'new SSLCtxBuilder()')

oie = ET.parse("/tmp/channel_from_oie.xml")
oie.getroot().find('.//sourceConnector/properties/script').text = script_text
oie.write("/tmp/channel_full_senaite.xml", xml_declaration=True, encoding='UTF-8')
PYEOF

# 4. PUT the channel to OIE
#    CRITICAL: Use --data-binary, NOT -d (which strips newlines!)
curl -s -k -b /tmp/oie_cookies.txt \
  -X PUT "https://localhost:8443/api/channels/15926a7a-aaa8-4c08-b62d-8647caec25b6" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  --data-binary @/tmp/channel_full_senaite.xml

# 5. Restart OIE to deploy the channel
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

# Check watermark file
docker exec oie cat /opt/engine/appdata/senaite_dr_watermark.txt

# Check MLLP listener is running
docker exec development-easy-openemr-1 pgrep -f mllp_listener.php
```

### Updating the Channel Script

When making changes to the channel script:

1. Edit `CH-SENAITE_DiagnosticReport_Poller.xml`
2. Run the Python injection script (Step 3 above)
3. PUT to OIE with `--data-binary` (Step 4 above)
4. Restart OIE: `docker restart oie`

**CRITICAL:** Always use `--data-binary` with curl, NEVER `-d`. The `-d` flag strips newlines from the file content, which turns the entire JavaScript into a single line. Since the script uses `//` comments, this causes the first comment to comment out the entire script, resulting in the channel appearing "started" but never polling.

### SSLCtxBuilder Fix

The source XML file uses `SSLCtxBuilder.create()` for HTTPS calls, but OIE requires `new SSLCtxBuilder()`. The Python injection script automatically applies this fix:

```python
script_text = script_text.replace('SSLCtxBuilder.create()', 'new SSLCtxBuilder()')
```

---

## Operations Guide

### Checking Channel Status

```bash
# Via OIE API
curl -s -k -b /tmp/oie_cookies.txt \
  "https://OIE_HOST:8443/api/channels/15926a7a-aaa8-4c08-b62d-8647caec25b6/status" \
  -H "X-Requested-With: XMLHttpRequest"

# Via Docker logs (look for latest POLL #)
docker logs oie --tail 50 2>&1 | grep "SENAITE-DR"

# Via mirth.log inside container
docker exec oie grep "SENAITE-DR" /opt/engine/logs/mirth.log | tail -20
```

### Reading Poll Summaries

After each poll that finds reports, a summary is logged:

```
[SENAITE-DR] ======================== POLL #1 SUMMARY ========================
[SENAITE-DR]  Total DiagnosticReports from SENAITE : 35
[SENAITE-DR]  ---
[SENAITE-DR]  Sent to OpenEMR (ACK=AA)            : 3
[SENAITE-DR]  Sent to OpenEMR (no ACK/unknown)    : 0
[SENAITE-DR]  Rejected by OpenEMR (ACK=AE/AR)     : 0
[SENAITE-DR]  ---
[SENAITE-DR]  Skipped - no patient reference       : 32
[SENAITE-DR]  Skipped - patient resolve failed     : 0
[SENAITE-DR]  Skipped - report fetch failed        : 0
[SENAITE-DR]  Skipped - no PDF attachment          : 0
[SENAITE-DR]  ---
[SENAITE-DR]  Total processed                     : 3
[SENAITE-DR]  Total skipped                       : 32
[SENAITE-DR]  ---
[SENAITE-DR]  Patients with reports sent:
[SENAITE-DR]    1. P000019 (Adrees, Ahmed)
[SENAITE-DR]    2. P000020 (Hameed, Rizwan)
[SENAITE-DR]  Watermark timestamp                 : 2026-06-24T08:53:51Z
[SENAITE-DR] ================================================================
```

### Per-Report Log Details

For each DiagnosticReport processed:

```
[SENAITE-DR]   REPORT 1/35
[SENAITE-DR]   SENAITE ID : DR-001234
[SENAITE-DR]   Status     : final
[SENAITE-DR]   Patient Ref: Patient/abc-def-123
[SENAITE-DR]   Updated    : 2026-06-23T05:14:00Z
[SENAITE-DR]   Patient    : Adrees, Ahmed (PID=P000019)
[SENAITE-DR]   PDF        : 49 KB (67924 base64 chars, source: download)
[SENAITE-DR]   MDM^T02    : ctrl=SENAITE_DR_20260623170016_4821 | doc=DR_DR-001234 | HL7 size=68432 bytes
[SENAITE-DR]   Sending to OpenEMR MLLP host.docker.internal:6661...
[SENAITE-DR]   DELIVERED  : OpenEMR ACK=AA (accepted)
```

### Resetting the Watermark

To re-process all reports (e.g., after fixing a bug):

```bash
# Delete the watermark file (next poll will look back 24h)
docker exec oie rm /opt/engine/appdata/senaite_dr_watermark.txt

# Or set a specific timestamp
docker exec oie sh -c 'echo "2026-06-01T00:00:00Z" > /opt/engine/appdata/senaite_dr_watermark.txt'
```

### Checking Documents in OpenEMR

After successful delivery, documents appear in OpenEMR under:
- **Patient Chart -> Documents -> SENAITE Diagnostic Reports**
- Category: `SENAITE Diagnostic Reports`
- Filename: `{timestamp}.pdf` (e.g., `20260623170016.pdf`)

---

## Troubleshooting

### Channel STARTED but no poll logs

**Cause:** Script has no newlines (all on one line). The `//` comments comment out everything.

**Fix:** Re-deploy using `--data-binary` instead of `-d` with curl:
```bash
curl ... --data-binary @/tmp/channel_full_senaite.xml   # CORRECT
curl ... -d @/tmp/channel_full_senaite.xml              # WRONG - strips newlines!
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

### Channel stops polling after a while

**Cause:** Thread interrupted or OIE scheduler issue.

**Fix:** Check logs for "POLLER STOPPED" message. Restart OIE if needed:
```bash
docker restart oie
```

---

## Known Issues & Fixes Applied

### 1. curl -d Strips Newlines (CRITICAL)

- **Issue:** `curl -d @file` strips carriage returns and newlines from the file content
- **Impact:** Entire JavaScript becomes one line; `//` comments kill the whole script
- **Symptom:** Channel shows STARTED, deploy logs appear, but zero poll logs
- **Fix:** Always use `--data-binary @file` for PUT requests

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
- **Fix:** Use file-based flag instead (`senaite_dr_stop.txt` on persistent volume)

### 6. globalMap Has No REST API Endpoint

- **Issue:** `globalMap` is in-memory only and has no API endpoint (404 on `/api/server/globalMap`)
- **Impact:** Cannot set/read globalMap values via the REST API
- **Fix:** Not used for stop/resume; file-based approach used instead

### 7. MLLP Listener Not Auto-Started

- **Issue:** The PHP MLLP listener daemon must be manually started after every OpenEMR container restart
- **Impact:** Documents sent by the poller get `MLLP result=DOWN` until listener is started
- **Fix (Dev):** Manual `docker exec -d` command
- **Fix (Production):** Add to OpenEMR container entrypoint script or use a process supervisor

---

## Production Deployment Checklist

For devops (Umer) to set up on the production/dev server:

1. **Docker Compose:**
   - Ensure OIE container has volume mount: `oie_appdata:/opt/engine/appdata`
   - Ensure OpenEMR container exposes port 6661 for MLLP
   - Ensure OIE can reach `lab.doctorsexpress.ky` on port 443

2. **Channel Deployment:**
   - Import the channel XML via OIE API using `--data-binary`
   - Verify channel UUID matches `15926a7a-aaa8-4c08-b62d-8647caec25b6`
   - Restart OIE to deploy

3. **MLLP Listener:**
   - Start `mllp_listener.php` inside OpenEMR container
   - Add to container entrypoint for auto-start on restart

4. **OpenEMR Database:**
   - Ensure `SENAITE Diagnostic Reports` document category exists in `categories` table
   - Run the migration/patch SQL if not already applied

5. **Verification:**
   - Check OIE logs for `[SENAITE-DR] POLL #1` messages
   - Check watermark file is being written
   - Submit a test lab report in SENAITE and verify it appears in OpenEMR

6. **Monitoring:**
   - Monitor OIE logs for `SENAITE-DR` entries
   - Watch for `ACK=AE` or `DOWN` patterns indicating delivery failures
   - Check watermark timestamp is advancing (not stuck)

---

*Last Updated: 2026-06-24*
*Channel Version: v2 (ch-senaite-dr-poller-v2)*
