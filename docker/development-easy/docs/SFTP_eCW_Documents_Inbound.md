# SFTP eCW Documents to OpenEMR — Implementation Guide

## Overview

eClinicalWorks (eCW) pushes reviewed documents to an SFTP server when a clinician marks them "Reviewed" in the eCW portal. A Mirth Connect OIE channel polls the SFTP server, parses filenames to identify patients and document categories, builds HL7 MDM^T02 messages with Base64-encoded document content, and sends them via MLLP to OpenEMR's inbound listener.

### Flow

```
eCW Portal                    SFTP Server              OIE Channel              OpenEMR
    │                              │                        │                      │
    │ [Clinician marks "Reviewed"] │                        │                      │
    │─────────────────────────────>│                        │                      │
    │                              │  [Poll every 60s]      │                      │
    │                              │<───────────────────────│                      │
    │                              │  [Read file + move]    │                      │
    │                              │───────────────────────>│                      │
    │                              │                        │  [Parse filename]    │
    │                              │                        │  [Extract category   │
    │                              │                        │   + account number]  │
    │                              │                        │  [Build MDM^T02]     │
    │                              │                        │  [MLLP send]         │
    │                              │                        │─────────────────────>│
    │                              │                        │                      │ [Match patient
    │                              │                        │                      │  by pubpid]
    │                              │                        │                      │ [Lookup category
    │                              │                        │                      │  from TXA-2]
    │                              │                        │                      │ [Store document]
    │                              │                        │  [ACK AA]            │
    │                              │                        │<─────────────────────│
    │                              │  [Move to processed/]  │                      │
```

### Why MDM^T02 via MLLP (not REST API)

1. **OpenEMR has a built-in MLLP listener** — no OAuth, no API client registration needed
2. **Patient matching by pubpid** — automatic via PID-3 segment
3. **Dynamic document categorization** — TXA-2 field maps to OpenEMR category names
4. **Loop prevention built in** — `$GLOBALS['_mdm_receiving_in_progress']` prevents re-push
5. **Binary support** — Base64-encoded documents in OBX ED type (enhanced in this implementation)
6. **ACK response** — OpenEMR sends HL7 ACK confirming receipt
7. **Self-contained channel** — no configurationMap entries needed, everything hardcoded in channel XML

---

## SFTP Server Details

| Key | Value |
|-----|-------|
| Host | `195.26.254.231` |
| Port | `22` |
| Username | `nexgen_sftp` |
| Password | `23Y32!!24@#11` |
| Directory | `/` (root — where eCW deposits files) |
| Protocol | SFTP (SSH File Transfer Protocol) |

### Directory Structure

```
/                          ← eCW deposits files here
├── processed/             ← Successfully processed files moved here
└── error/                 ← Failed files moved here
```

---

## Filename Convention

eCW uses the following naming pattern when pushing documents to SFTP:

```
{CategoryName}_{YYYY-MM-DD}_{AccountNo}.{ext}~{AccountNo}-{YYYYMMDDHHMMSS}.{ext}
```

### Parsing Rules

| Component | Source | How Extracted |
|-----------|--------|---------------|
| **Category Name** | Before `~`, everything before `_YYYY-MM-DD` pattern | e.g., "Psych Notes" |
| **Patient Account #** | After `~`, before last `-` | e.g., "56112" → maps to OpenEMR `pubpid` |
| **Timestamp** | After `~`, after last `-`, before `.ext` | e.g., "20260421110600" |
| **Extension** | After last `.` | e.g., "pdf" |

### Examples

| Filename on SFTP | Category | Account # | Timestamp | Extension |
|------------------|----------|-----------|-----------|-----------|
| `Psych Notes_2026-04-16_56112.pdf~56112-20260421110600.pdf` | Psych Notes | 56112 | 2026-04-21 11:06:00 | pdf |
| `Lab Report_2026-04-20_ACC123.pdf~ACC123-20260420150000.pdf` | Lab Report | ACC123 | 2026-04-20 15:00:00 | pdf |
| `Imaging_Results~PAT9876-20260421150000.dcm` | Imaging | PAT9876 | 2026-04-21 15:00:00 | dcm |

---

## Patient Matching: eCW Account Number → OpenEMR pubpid

The eCW account number (e.g., `56112`) is extracted from the filename and placed in PID-3 of the MDM^T02 message. OpenEMR's `match_patient()` function (enhanced in this implementation) checks `pubpid` first — if a patient's External ID matches, it's used immediately.

**Code change:** `interface/orders/receive_hl7_results.inc.php` — `match_patient()` now checks `pubpid` before SSN/name/DOB matching.

**CRITICAL Prerequisite:** Each patient's `pubpid` (External ID) in OpenEMR MUST be populated with their eCW account number. Without this mapping, the channel cannot identify which patient to attach the document to.

### How to set pubpid

**Option 1 — Via OpenEMR UI:** Patient > Demographics > External ID field > enter eCW account number

**Option 2 — Via API:**
```bash
PUT /api/patient/{uuid}  with  {"pubpid": "56112"}
```

**Option 3 — Bulk SQL update (if you have a mapping list):**
```sql
UPDATE patient_data SET pubpid = '56112' WHERE fname = 'John' AND lname = 'Smith' AND DOB = '1990-01-15';
```

---

## Document Categorization: Filename → TXA-2 → OpenEMR Category

The channel extracts the category name from the filename (e.g., "Psych Notes" from `Psych Notes_2026-04-16_56112.pdf`) and places it in the TXA-2 (Document Type) field of the MDM^T02 message.

OpenEMR's TXA handler checks if a category with that exact name exists:
- **Match found** → document is filed under that category
- **No match** → falls back to the global `MDM Document Category Name` setting (default: "Lab Report")

**Prerequisite:** Create document categories in OpenEMR (Administration > Documents > Categories) matching the eCW document type names (e.g., "Psych Notes", "Lab Report", etc.).

---

## High-Water Mark: How Old Files Are Skipped

When the channel is deployed, the SFTP folder may already contain old files. To avoid processing them all, the channel uses a **high-water mark** pattern:

1. **On deploy**: The deploy script records the current timestamp in `globalChannelMap`
2. **On each file**: The file's timestamp (from filename) is compared against the high-water mark
3. **Old file** (timestamp < mark): Silently moved to `processed/` without sending to OpenEMR
4. **New file** (timestamp >= mark): Processed normally, sent via MLLP
5. **After success**: The high-water mark is updated to the latest file's timestamp

This ensures:
- Old files already on SFTP when the channel starts are skipped cleanly
- Each file is only sent to OpenEMR once
- Files moved to `processed/` are never re-read by the SFTP poller

---

## OpenEMR Code Changes

### 1. `match_patient()` — pubpid matching (receive_hl7_results.inc.php)

Added pubpid as the highest-priority match criterion:
```php
function match_patient($ptarr) {
    // Check pubpid (External ID) first — strongest match when provided
    $in_pubpid = isset($ptarr['pubpid']) ? trim($ptarr['pubpid']) : '';
    if ($in_pubpid !== '') {
        $pubpid_res = sqlQuery(
            "SELECT pid FROM patient_data WHERE pubpid IS NOT NULL AND pubpid != '' AND pubpid = ? LIMIT 1",
            array($in_pubpid)
        );
        if (!empty($pubpid_res['pid'])) {
            return intval($pubpid_res['pid']);
        }
    }
    // ... existing SSN/name/DOB matching continues ...
}
```

### 2. `rhl7FlushMDM()` — binary document support (receive_hl7_results.inc.php)

Extended to accept binary data parameters. When binary data is present, stores with proper MIME type instead of text/plain:
```php
function rhl7FlushMDM($patient_id, $mdm_docname, $mdm_datetime, $mdm_text,
    $mdm_category_id, $provider, $mdm_binary_data = null,
    $mdm_binary_ext = '', $mdm_binary_mime = '')
```

### 3. MDM OBX ED type handling (receive_hl7_results.inc.php)

Added ED (Encapsulated Data) parsing in the MDM OBX handler, using the same `rhl7DecodeData()` function already used for ORU^R01:
```php
} elseif ($a[2] == 'ED') {
    $tmp = explode($d2, $a[5]);
    $mdm_binary_ext = strtolower($tmp[2] ?? 'pdf');
    $enctype = $tmp[3] ?? 'Base64';
    $mdm_binary_data = rhl7DecodeData($enctype, $tmp[4] ?? '');
    $mdm_binary_mime = rhl7MimeType($mdm_binary_ext);
}
```

### 4. TXA-2 dynamic document category (receive_hl7_results.inc.php)

The TXA-2 field (Document Type) is now used to dynamically set the document category. If TXA-2 matches an existing category name in OpenEMR, that category is used instead of the global `MDM Document Category Name` setting:
```php
} elseif ('TXA' == $a[0] && 'MDM' == $msgtype) {
    $context = $a[0];
    $mdm_datetime = rhl7DateTime($a[4]);
    $mdm_docname = rhl7Text($a[12]);
    // TXA-2 overrides category if it matches an existing category
    $txa2_doctype = isset($a[2]) ? trim($a[2]) : '';
    if ($txa2_doctype !== '') {
        $txa2_catrow = sqlQuery(
            "SELECT id FROM categories WHERE name = ?",
            array($txa2_doctype)
        );
        if (!empty($txa2_catrow['id'])) {
            $mdm_category_id = $txa2_catrow['id'];
        }
    }
}
```

---

## MDM^T02 Message Format

The OIE channel builds this HL7 message:

```
MSH|^~\&|OIE_ECW_SFTP|ECW|OPENEMR|FAC|{timestamp}||MDM^T02|{ctrl_id}|P|2.3
EVN|T02|{timestamp}
PID|1|{ecw_account_number}|{ecw_account_number}||||||||||||||
PV1|1|O
TXA|1|{category_name}|AP|{ecw_timestamp}|||||||||{doc_id}||||{filename}|AU
OBX|1|ED|DOC001^Document Content||OIE_ECW^Application^{ext}^Base64^{base64_data}
```

### Segment Details

| Segment | Key Fields | Purpose |
|---------|-----------|---------|
| MSH | MSH-9: MDM^T02, MSH-10: unique control ID | Message header |
| EVN | EVN-1: T02 | Event type |
| PID | PID-3: eCW account number | Patient matching via pubpid |
| PV1 | PV1-2: O (outpatient) | Visit context |
| TXA | TXA-2: category name, TXA-4: datetime, TXA-12: doc ID | Document metadata + dynamic category |
| OBX | OBX-2: ED, OBX-5: Base64-encoded file content | Document binary data |

### OBX-5 ED Format (5 components)

```
{source}^{type}^{subtype/extension}^{encoding}^{data}
```

Example: `OIE_ECW^Application^pdf^Base64^JVBERi0xLjQK...`

---

## OIE Channel Architecture (v4)

### Channel Properties

| Property | Value |
|----------|-------|
| Channel ID | `sftp-ecw-docs-inbound-v4` |
| Channel Name | `SFTP_eCW_Documents_to_OpenEMR` |
| Source | JavaScript Reader (self-looping, `pollOnStart: true`) |
| Destination | Channel Writer (no-op — all logic is in source script) |
| Data Types | RAW in/out |
| Poll Interval | 60s (managed by internal `while` loop, NOT Mirth scheduler) |
| Stop Mechanism | `globalMap` flag set by companion control channel |
| configurationMap | **NONE** — everything is hardcoded in the channel |

### Companion Control Channel

| Property | Value |
|----------|-------|
| Channel ID | `ecw-sftp-control-v1` |
| Channel Name | `ECW_SFTP_Control` |
| Source | HTTP Listener on port **1234** |
| Purpose | Kill switch — stop/start the SFTP poller via HTTP call |
| Endpoint | `GET /ecw-sftp-control?action=stop\|start\|status` |

### Channel Structure

```
SFTP_eCW_Documents_to_OpenEMR (JavaScript Reader, self-loop)
│
├── Deploy Script:
│   └── Log architecture info (v4, globalMap stop)
│
├── Source: JavaScript Reader (pollOnStart fires once)
│   └── while(!shouldStop()) loop:
│       1. Open SFTP session (JSch)
│       2. List files in /documents
│       3. For each file:
│          a. Skip if directory or hidden
│          b. Skip if mtime < 5s (still being written)
│          c. Read file bytes
│          d. Parse filename → category, account#, extension
│          e. Base64 encode
│          f. Build MDM^T02 HL7 message
│          g. Send via MLLP (TCP socket)
│          h. Move to processed/ (success) or error/ (failure)
│       4. Close SFTP session
│       5. sleepOrExit(60s) — checks shouldStop() every 2s
│
├── Destination: Channel Writer (no-op, unused)
│
└── shouldStop() checks:
    ├── globalMap.get('ECW_SFTP_STOP') === 'true'
    └── Thread.currentThread().isInterrupted()

ECW_SFTP_Control (HTTP Listener on port 1234)
│
├── Source: HTTP Listener at /ecw-sftp-control
├── Destination: Channel Writer (no-op)
└── Postprocessor: Handles ?action= parameter
    ├── action=stop  → globalMap.put('ECW_SFTP_STOP', 'true')
    ├── action=start → globalMap.put('ECW_SFTP_STOP', 'false')
    └── action=status → reads current flag value
```

### Hardcoded Values in Channel (change for production)

| Value | Location | Current (Local Dev) |
|-------|----------|-------------------|
| SFTP host | Source script `sftpHost` variable | `195.26.254.231` |
| SFTP credentials | Source script `sftpUser` / `sftpPass` | `nexgen_sftp` / `23Y32!!24@#11` |
| MLLP host | Source script `mllpHost` variable | `192.168.1.215` |
| MLLP port | Source script `mllpPort` variable | `6661` |

---

## MLLP Listener Setup (CRITICAL)

The MLLP listener is a **PHP CLI daemon** (`library/mllp_listener.php`) that runs inside the OpenEMR container. It is **NOT auto-started** — it must be launched manually.

### How it works

- Listens on TCP port 6661 (configurable) using PHP `stream_socket_server()`
- Accepts MLLP-framed HL7 messages
- Routes by message type: ORU → lab results, MDM → document storage, ADT → patient, etc.
- Returns HL7 ACK (AA/AE/AR)
- Runs as a long-lived process until killed

### Starting the MLLP Listener

```bash
# Start in background (detached)
docker exec -d <openemr_container> php /var/www/localhost/htdocs/openemr/library/mllp_listener.php

# Example for local dev:
docker exec -d development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/library/mllp_listener.php

# Verify it's running:
docker exec <openemr_container> ps aux | grep mllp
```

### Stopping the MLLP Listener

```bash
docker exec <openemr_container> pkill -f mllp_listener.php
```

### IMPORTANT: The listener does NOT auto-restart

After any OpenEMR container restart, you MUST manually re-start the listener. See the "Production Setup" section for how to automate this.

---

## OpenEMR Settings (Admin > Globals > Connectors)

| Setting | Value | Purpose |
|---------|-------|---------|
| Enable Inbound MLLP Listener | **Checked** | Master toggle for the MLLP daemon |
| MLLP Listener Port | `6661` | TCP port the listener binds to |
| MLLP Allowed Source IPs | See below | IP whitelist (empty = allow all) |
| MDM Document Category Name | `Lab Report` | Fallback category when TXA-2 doesn't match |

### MLLP Allowed Source IPs

This setting restricts which IP addresses can connect to the MLLP listener.

- **Empty** = allow all connections (simplest, use during development)
- **Specific IP** = only that IP can connect

The source IP depends on your network setup — see the "Port & Network Setup" section.

---

## Port & Network Setup

### The Problem

The OIE channel runs inside the OIE Docker container. It needs to send MLLP messages to OpenEMR's MLLP listener (port 6661) running inside the OpenEMR Docker container. If they're on different Docker networks, they can't talk directly by container name.

### The Solution: Expose port 6661 on OpenEMR, use host IP

1. OpenEMR's docker-compose maps port `6661:6661` (container → host)
2. The MLLP listener runs inside the container on port 6661
3. The OIE channel connects to `<host_machine_IP>:6661`
4. Docker routes the connection from host port 6661 into the OpenEMR container

### Port 6661 Conflict

**IMPORTANT:** Only ONE container can map host port 6661. If both OIE and OpenEMR docker-compose files map `6661:6661`, only the first one started will succeed.

**Resolution:** Remove `6661:6661` from OIE's docker-compose. OIE does not use port 6661 internally — it was reserved but unused. OpenEMR needs it for the MLLP listener.

### Local Development Setup

| Component | Network | IP from OIE's perspective |
|-----------|---------|--------------------------|
| OIE | `healthcare_setup_healthcare_net` | — |
| OpenEMR | `development-easy_default` | `192.168.1.215:6661` (via host) |

Channel uses: `mllpHost = '192.168.1.215'`, `mllpPort = 6661`

---

## Prerequisites Checklist

### OpenEMR Code
- [ ] **Deploy updated `receive_hl7_results.inc.php`** with all 4 changes (pubpid matching, binary ED support, TXA-2 category, binary params in rhl7FlushMDM calls)

### OpenEMR Settings
- [ ] **Enable MLLP Listener**: Admin > Globals > Connectors > Enable Inbound MLLP Listener = checked
- [ ] **MLLP Port**: Set to `6661` (default)
- [ ] **MLLP Allowed Source IPs**: Set appropriately (see production section)
- [ ] **MDM Document Category Name**: Set fallback category (e.g., "Lab Report")
- [ ] **Start MLLP listener daemon**: `docker exec -d <container> php .../library/mllp_listener.php`

### OpenEMR Data
- [ ] **Patient pubpid mapping**: Populate `pubpid` with eCW account numbers for all patients
- [ ] **Document categories**: Create categories matching eCW doc type names (e.g., "Psych Notes")

### Docker / Network
- [ ] **Port 6661 on OpenEMR**: Ensure OpenEMR's docker-compose has `6661:6661`
- [ ] **Port 6661 NOT on OIE**: Remove `6661:6661` from OIE's docker-compose (if present)
- [ ] **Recreate containers**: After port changes, recreate both containers

### SFTP Server
- [ ] **Create directories**: Create `processed/` and `error/` subdirectories on SFTP server

### OIE Channel
- [ ] **Update MLLP host IP**: Edit channel XML, set `mllpHost` to the correct IP
- [ ] **Deploy channel**: Import and deploy via OIE admin API

---

## Local Development Deployment

### Channel File Location

```
/Users/apple/Desktop/Archive 4/healthcare_setup/oie/channels/SFTP_eCW_Documents_to_OpenEMR.xml
```

### Step-by-step

```bash
# 1. Start MLLP listener (if not already running)
docker exec -d development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/library/mllp_listener.php

# 2. Verify listener is running
docker exec development-easy-openemr-1 ps aux | grep mllp
# Should show: php /var/www/localhost/htdocs/openemr/library/mllp_listener.php

# 3. Verify port 6661 is reachable
nc -z -w 2 192.168.1.215 6661 && echo "MLLP reachable"

# 4. Login to OIE
curl -sk -X POST 'https://localhost:8443/api/users/_login' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -H 'X-Requested-With: XMLHttpRequest' \
  -c /tmp/oie_cookies.txt -d 'username=admin&password=admin'

# 5. Delete existing channel (if any)
curl -sk -X DELETE 'https://localhost:8443/api/channels/sftp-ecw-docs-inbound-v4' \
  -H 'X-Requested-With: XMLHttpRequest' -b /tmp/oie_cookies.txt

# 6. Restart oie_db + oie (clear DB cache)
docker restart oie_db && sleep 10 && docker restart oie && sleep 15

# 7. Re-login (session lost after restart)
curl -sk -X POST 'https://localhost:8443/api/users/_login' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -H 'X-Requested-With: XMLHttpRequest' \
  -c /tmp/oie_cookies.txt -d 'username=admin&password=admin'

# 8. Import channel
curl -sk -X POST 'https://localhost:8443/api/channels' \
  -H 'Content-Type: application/xml' -H 'X-Requested-With: XMLHttpRequest' \
  -b /tmp/oie_cookies.txt \
  --data-binary '@/Users/apple/Desktop/Archive 4/healthcare_setup/oie/channels/SFTP_eCW_Documents_to_OpenEMR.xml'

# 9. Deploy channel
curl -sk -X POST 'https://localhost:8443/api/channels/sftp-ecw-docs-inbound-v4/_deploy' \
  -H 'X-Requested-With: XMLHttpRequest' -b /tmp/oie_cookies.txt

# 10. Restart OIE
docker restart oie
```

---

## Production Setup Guide

This section describes everything needed to set up the SFTP → OpenEMR document flow on a production server. Share this with your DevOps team.

### Architecture Overview (Production)

```
eCW Portal → SFTP Server (195.26.254.231) → OIE Container → OpenEMR Container
                                              (Mirth Connect)    (MLLP listener on 6661)
```

Both OIE and OpenEMR containers must be on the same server (or network-reachable).

### 1. OpenEMR Code Deployment

The following file has been modified and must be deployed to the production OpenEMR instance:

**File:** `interface/orders/receive_hl7_results.inc.php`

**Changes:**
- `match_patient()` — added pubpid as highest-priority match
- `rhl7FlushMDM()` — added binary document support (3 new params)
- MDM OBX handler — added ED (Encapsulated Data) type parsing
- TXA handler — added TXA-2 dynamic category lookup

Deploy this file to the production OpenEMR codebase and clear any PHP opcode cache.

### 2. Docker Port Configuration

**CRITICAL:** Port 6661 must be mapped on the OpenEMR container, NOT on the OIE container.

#### Commands for DevOps:

```bash
# Check if port 6661 is already mapped to a container
docker ps --format "table {{.Names}}\t{{.Ports}}" | grep 6661

# If OIE has port 6661, remove it from OIE's docker-compose.yml:
# Find the line "- "6661:6661"" under the oie service and DELETE it

# Ensure OpenEMR's docker-compose.yml has port 6661 mapped:
# Under the openemr service, in the ports section, add:
#   - "6661:6661"

# Recreate both containers after changes:
docker compose down oie && docker compose up -d oie
docker compose down openemr && docker compose up -d openemr

# Verify OpenEMR has port 6661:
docker port <openemr_container> | grep 6661
# Expected: 6661/tcp -> 0.0.0.0:6661
```

### 3. OpenEMR Global Settings

Configure via **Admin > Globals > Connectors** in the OpenEMR UI:

| Setting | Value | Notes |
|---------|-------|-------|
| Enable Inbound MLLP Listener | **Checked** | Master toggle |
| MLLP Listener Port | `6661` | Must match the docker port mapping |
| MLLP Allowed Source IPs | See below | Restrict to OIE's source IP |
| MDM Document Category Name | `Lab Report` | Fallback when TXA-2 doesn't match a category |

#### Finding the correct Allowed Source IP

The MLLP listener sees connections from the **Docker gateway IP** (not the OIE container's internal IP), because the connection comes through the host's port mapping.

```bash
# From the production server, find the Docker bridge gateway:
docker network inspect bridge --format '{{range .IPAM.Config}}{{.Gateway}}{{end}}'
# Typical result: 172.17.0.1

# OR find what IP the host uses on the Docker bridge:
ip addr show docker0 | grep inet
# Typical result: inet 172.17.0.1/16
```

Set `MLLP Allowed Source IPs` to this gateway IP (e.g., `172.17.0.1`).

**If unsure**, leave it **empty** (allows all IPs) during initial setup, then check the MLLP listener logs to see what source IP appears, and lock it down afterward.

### 4. Start the MLLP Listener

The MLLP listener is a PHP CLI daemon that must be started manually inside the OpenEMR container:

```bash
# Start the MLLP listener (background)
docker exec -d <openemr_container> php /var/www/localhost/htdocs/openemr/library/mllp_listener.php

# Verify it's running
docker exec <openemr_container> ps aux | grep mllp_listener
# Expected: php /var/www/localhost/htdocs/openemr/library/mllp_listener.php

# Verify port 6661 is reachable from the host
nc -z -w 2 localhost 6661 && echo "MLLP OK" || echo "MLLP NOT LISTENING"
```

#### Auto-start on container restart (RECOMMENDED for production)

The MLLP listener does NOT auto-start when the container restarts. Add one of these:

**Option A — Supervisor (recommended):** Add a supervisor config inside the OpenEMR container:
```ini
# /etc/supervisor/conf.d/mllp_listener.conf
[program:mllp_listener]
command=php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
autostart=true
autorestart=true
stderr_logfile=/var/log/mllp_listener.err.log
stdout_logfile=/var/log/mllp_listener.out.log
```

**Option B — Docker entrypoint wrapper:** Create a startup script that launches the MLLP listener alongside Apache:
```bash
#!/bin/bash
# Start MLLP listener in background
php /var/www/localhost/htdocs/openemr/library/mllp_listener.php &
# Start Apache (original entrypoint)
exec /usr/local/bin/openemr-cmd apache-foreground
```

**Option C — Cron-based health check (simplest):** Add a cron job inside the container that checks if the listener is running and restarts it if not:
```bash
# Add to crontab inside the OpenEMR container:
* * * * * pgrep -f mllp_listener.php > /dev/null || php /var/www/localhost/htdocs/openemr/library/mllp_listener.php &
```

**Option D — Host-level cron (if no container access):**
```bash
# Add to the host machine's crontab:
* * * * * docker exec <openemr_container> bash -c 'pgrep -f mllp_listener.php > /dev/null || php /var/www/localhost/htdocs/openemr/library/mllp_listener.php &'
```

### 5. SFTP Server Preparation

```bash
# Connect to SFTP server and create required directories
sftp nexgen_sftp@195.26.254.231 <<'EOF'
mkdir processed
mkdir error
ls -la
EOF
```

### 6. Patient pubpid Mapping

Every patient who will receive eCW documents must have their `pubpid` set to their eCW account number.

```bash
# Check current pubpid values:
docker exec <openemr_container> bash -c "mysql -u root -p\$MYSQL_ROOT_PASS openemr \
  -e \"SELECT pid, fname, lname, pubpid FROM patient_data WHERE pubpid IS NOT NULL AND pubpid != '' LIMIT 20;\""

# Set pubpid for a specific patient:
docker exec <openemr_container> bash -c "mysql -u root -p\$MYSQL_ROOT_PASS openemr \
  -e \"UPDATE patient_data SET pubpid = '<ECW_ACCOUNT_NUMBER>' WHERE pid = <OPENEMR_PID>;\""
```

### 7. Document Categories

Create categories in OpenEMR matching the eCW document type names. Go to **Administration > Documents > Categories** and add categories like:
- `Psych Notes`
- `Lab Report`
- `Imaging`
- (any other document types eCW uses)

If a category doesn't exist when a document arrives, the fallback `MDM Document Category Name` global setting is used (default: "Lab Report").

### 8. Update Channel XML for Production

Before deploying to the production OIE, edit the channel XML to update the MLLP host IP:

```
File: SFTP_eCW_Documents_to_OpenEMR.xml
```

Find and update this line in the destination script:
```javascript
// CHANGE THIS to the production server's IP or hostname
var mllpHost = '192.168.1.215';  // ← replace with production IP
var mllpPort = 6661;
```

**How to find the correct IP:**
```bash
# If OIE and OpenEMR are on the same server, use the server's IP:
hostname -I | awk '{print $1}'

# If they're on different servers, use the OpenEMR server's IP/hostname
```

### 9. Deploy Channel to Production OIE

```bash
# Login to OIE admin API
curl -sk -X POST 'https://<OIE_HOST>:8443/api/users/_login' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -H 'X-Requested-With: XMLHttpRequest' \
  -c /tmp/oie_cookies.txt -d 'username=admin&password=admin'

# Delete existing channel (if any)
curl -sk -X DELETE 'https://<OIE_HOST>:8443/api/channels/sftp-ecw-docs-inbound-v4' \
  -H 'X-Requested-With: XMLHttpRequest' -b /tmp/oie_cookies.txt

# Import channel (use PUT for live server, POST for local)
# For live OIE server:
curl -sk -X PUT 'https://<OIE_HOST>:8443/api/channels/sftp-ecw-docs-inbound-v4' \
  -H 'Content-Type: application/xml' -H 'X-Requested-With: XMLHttpRequest' \
  -b /tmp/oie_cookies.txt \
  --data-binary '@SFTP_eCW_Documents_to_OpenEMR.xml'

# Deploy
curl -sk -X POST 'https://<OIE_HOST>:8443/api/channels/sftp-ecw-docs-inbound-v4/_deploy' \
  -H 'X-Requested-With: XMLHttpRequest' -b /tmp/oie_cookies.txt
```

### 10. Production Verification

```bash
# 1. Verify MLLP listener is running inside OpenEMR container
docker exec <openemr_container> ps aux | grep mllp_listener

# 2. Verify port 6661 is mapped on OpenEMR container
docker port <openemr_container> | grep 6661

# 3. Verify OIE can reach OpenEMR MLLP from inside OIE container
docker exec <oie_container> bash -c "timeout 2 bash -c 'echo test > /dev/tcp/<OPENEMR_IP>/6661' 2>&1 && echo 'OK' || echo 'FAILED'"

# 4. Check OIE channel status
curl -sk 'https://<OIE_HOST>:8443/api/channels/sftp-ecw-docs-inbound-v4/status' \
  -H 'X-Requested-With: XMLHttpRequest' -b /tmp/oie_cookies.txt

# 5. Place a test file on SFTP
sftp nexgen_sftp@195.26.254.231 <<'EOF'
put test.pdf "Test_Doc_2026-04-22_56112.pdf~56112-20260422180000.pdf"
EOF

# 6. Wait 60 seconds, then check:
#    - OIE dashboard for message processing
#    - OpenEMR patient Documents tab for the uploaded file
#    - SFTP processed/ directory for the moved file
```

---

## Production Checklist — For DevOps

Hand this to your DevOps team. Each item must be completed in order.

### Server-Side Tasks (DevOps)

```
□ 1. Deploy updated receive_hl7_results.inc.php to production OpenEMR codebase
□ 2. Ensure port 6661 is mapped on OpenEMR container (docker-compose: "6661:6661")
□ 3. Ensure port 6661 is NOT mapped on OIE container (remove if present)
□ 4. Recreate containers if port mappings changed
□ 5. Start MLLP listener:
     docker exec -d <openemr_container> php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
□ 6. Set up auto-restart for MLLP listener (supervisor/cron — see options above)
□ 7. Verify MLLP listener:
     docker exec <openemr_container> ps aux | grep mllp
     nc -z -w 2 localhost 6661
□ 8. Create SFTP directories:
     sftp nexgen_sftp@195.26.254.231 → mkdir processed; mkdir error
□ 9. Test connectivity from OIE to OpenEMR MLLP:
     docker exec <oie_container> bash -c "timeout 2 bash -c 'echo > /dev/tcp/<IP>/6661' && echo OK || echo FAIL"
```

### Application-Side Tasks (Admin / You)

```
□ 1. OpenEMR > Admin > Globals > Connectors:
     - Enable Inbound MLLP Listener = checked
     - MLLP Listener Port = 6661
     - MLLP Allowed Source IPs = <gateway IP or empty>
     - MDM Document Category Name = Lab Report (fallback)
□ 2. OpenEMR > Administration > Documents > Categories:
     - Create "Psych Notes" category (and any other eCW doc types)
□ 3. Set patient pubpid values to eCW account numbers
□ 4. Update channel XML: change mllpHost to production IP
□ 5. Deploy channel to production OIE
□ 6. Test with a sample file on SFTP
```

---

## Testing

### Test 1: Happy Path

```bash
# Place a test file on SFTP with a known patient's eCW account number
sftp nexgen_sftp@195.26.254.231 <<'EOF'
put test_document.pdf "Psych Notes_2026-04-22_56112.pdf~56112-20260422180000.pdf"
ls
EOF

# Wait 60s for poll cycle
# Check OIE dashboard — should show MDM^T02 sent, ACK=AA received
# Check OpenEMR — patient's Documents tab should show the file under "Psych Notes" category
```

### Test 2: Verify File Moved

```bash
sftp nexgen_sftp@195.26.254.231 <<'EOF'
ls processed/
EOF
# Should see: Psych Notes_2026-04-22_56112.pdf~56112-20260422180000.pdf
```

### Test 3: Unknown Patient

```bash
sftp nexgen_sftp@195.26.254.231 <<'EOF'
put test_document.pdf "Test_Report_2026-04-22_UNKNOWN999.pdf~UNKNOWN999-20260422180000.pdf"
EOF
# Wait 60s — OpenEMR returns AE (no patient match) → file moves to error/
```

### Test 4: Bad Filename

```bash
sftp nexgen_sftp@195.26.254.231 <<'EOF'
put test_document.pdf "bad_filename.pdf"
EOF
# File parsing fails in Step 1 → moves to error/
```

### Test 5: Old File (Before Cutoff)

```bash
# File with old timestamp — should be skipped and moved to processed/
sftp nexgen_sftp@195.26.254.231 <<'EOF'
put test_document.pdf "Old_Doc_2025-01-01_56112.pdf~56112-20250101120000.pdf"
EOF
# Channel skips it (timestamp before high-water mark) → moves to processed/ without sending
```

---

## Troubleshooting

| Symptom | Cause | Fix |
|---------|-------|-----|
| No files processed | SFTP connection failed | Check host/port/credentials in channel XML |
| "Patient not found" (AE ACK) | pubpid not set for this patient | Set patient's External ID to eCW account number |
| MLLP connection refused | Listener not running | Start: `docker exec -d <container> php .../mllp_listener.php` |
| MLLP connection refused | Port 6661 not mapped on OpenEMR | Add `6661:6661` to OpenEMR docker-compose, recreate container |
| MLLP connection refused | Port 6661 mapped on OIE instead | Remove `6661:6661` from OIE docker-compose, recreate both |
| MLLP connection timeout | Wrong IP in channel | Check `mllpHost` in destination script matches OpenEMR's reachable IP |
| IP rejected by listener | MLLP Allowed Source IPs too restrictive | Clear the field or add the correct source IP |
| Document stored as text | ED parsing failed | Check OBX format has exactly 5 `^`-separated components |
| Document in wrong category | Category name doesn't match | Create matching category in OpenEMR, or check filename parsing |
| Document in "Lab Report" | TXA-2 category not found | Create the category name in OpenEMR Administration |
| Old files being processed | High-water mark not working | Check deploy script sets `globalChannelMap.put('lastProcessedTimestamp')` |
| Document pushed back to eCW | Loop prevention failed | Check `_mdm_receiving_in_progress` flag in code |
| "Invalid filename format" | Bad naming convention | Verify eCW uses `{name}_{date}_{acct}.{ext}~{acct}-{timestamp}.{ext}` |
| Listener dies after container restart | Not auto-started | Set up supervisor/cron (see Production Setup section) |

---

## Key Files Reference

| File | Purpose |
|------|---------|
| `interface/orders/receive_hl7_results.inc.php` | HL7 inbound processing (modified: pubpid matching, binary ED, TXA-2 category) |
| `library/mllp_listener.php` | MLLP daemon script (start manually) |
| `library/mllp_inbound_handlers.inc.php` | Inbound HL7 message type routing |
| `SFTP_eCW_Documents_to_OpenEMR.xml` | OIE SFTP poller channel XML (v4) |
| `ECW_SFTP_Control.xml` | OIE kill switch control channel XML (HTTP on port 1234) |
| `docker/development-easy/docker-compose.yml` | Local OpenEMR docker-compose (port 6661 mapping) |

---

## Channel v4: Self-Looping JavaScript Reader with Kill Switch (Current Architecture)

### Evolution: Why v4 Exists

| Version | Architecture | Problem |
|---------|-------------|---------|
| **v1** | File Reader (SFTP) + Mirth poll scheduler | Mirth's poll scheduler **never fires a second poll** — confirmed broken for both File Reader AND JavaScript Reader connectors |
| **v2** | Self-looping JavaScript Reader | Polling works, but **no way to stop it without restarting the container** — unacceptable for production |
| **v3** | JavaScript Reader + Mirth scheduler (no self-loop) | Attempted to use `pollingFrequency: 60000` without a while loop — **same broken scheduler, zero polls after first** |
| **v4** | Self-looping JavaScript Reader + `globalMap` stop flag + HTTP control channel | Reliable polling AND production-safe stop mechanism via HTTP call |

### The Core Problem: Mirth's Poll Scheduler Is Broken

Mirth Connect 4.5.2 (OIE variant) has a fundamental issue: **the built-in poll scheduler silently stalls after the first execution** for both File Reader and JavaScript Reader connectors. The channel shows "STARTED" in the dashboard but never fires a second poll. This was confirmed through multiple tests:

- v1 with File Reader + `pollingFrequency: 60000` → first poll OK, second poll never fires
- v3 with JavaScript Reader + `pollingFrequency: 60000` (no while loop) → first poll OK, second poll never fires

The only reliable polling pattern is a **self-looping script** that runs inside the first (and only) poll, managing its own sleep/retry cycle.

### The Stop Problem: Self-Loops Are Hard to Kill

A self-looping channel holds a thread permanently. Standard Mirth stop mechanisms fail:

| Method | Result |
|--------|--------|
| Mirth `_stop` API | Returns 204 but channel stays STARTED — the thread doesn't stop |
| Mirth `_undeploy` API | NullPointerException — thread can't be interrupted |
| `configurationMap` flag via REST API | Changes are **cached at startup** — running scripts never see updates |
| Delete channel + restart container | Works but **not acceptable for production** (no Docker access from remote) |

The solution: **`globalMap`** — a server-wide key-value store that is **readable in real-time** by all running channel scripts. There's no REST API for `globalMap`, but a companion HTTP Listener channel can set values in it.

### How It Works: Two Channels Working Together

```
                          ┌──────────────────────────────────────┐
  HTTP Request            │  ECW_SFTP_Control (port 1234)        │
  ?action=stop  ────────> │  Sets globalMap('ECW_SFTP_STOP')     │
                          └──────────────┬───────────────────────┘
                                         │
                                   globalMap (server-wide, real-time)
                                         │
                          ┌──────────────┴───────────────────────┐
                          │  SFTP_eCW_Documents_to_OpenEMR       │
                          │  Checks globalMap every 2 seconds    │
                          │  Exits loop when flag = 'true'       │
                          └──────────────────────────────────────┘
```

**SFTP Channel** (`sftp-ecw-docs-inbound-v4`):
- JavaScript Reader with `pollOnStart: true` — fires once on deploy
- Internal `while(!isInterrupted())` loop runs forever, never exits
- `isPaused()` checks `globalMap.get('ECW_SFTP_STOP')` — when `true`, the loop skips SFTP work and just sleeps
- When the flag is cleared via `?action=start`, the loop automatically resumes polling on the next cycle
- No redeploy or container restart needed to resume

**Control Channel** (`ecw-sftp-control-v1`):
- HTTP Listener on port 1234 at path `/ecw-sftp-control`
- Accepts `?action=stop`, `?action=start`, `?action=status`
- Sets/reads `globalMap.put('ECW_SFTP_STOP', ...)` in the postprocessor script
- Returns JSON response confirming the action

### How to Stop and Start SFTP Polling — Curl Commands

All commands below work without Docker access — just HTTP calls. Replace the host as needed:
- **Local dev:** `localhost`
- **Production:** `195.26.240.104`

#### Step 1: Check if polling is active

```bash
# Local dev
curl -sL 'http://localhost:1234/ecw-sftp-control?action=status'

# Production
curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=status'

# Response when ACTIVE:
# {"status":"info","ecw_sftp_stop":"not set","message":"Polling is ACTIVE"}
#
# Response when STOPPED:
# {"status":"info","ecw_sftp_stop":"true","message":"Polling is STOPPED"}
```

#### Step 2: Stop polling

The SFTP poller will exit its loop within ~2 seconds of this call:

```bash
# Local dev
curl -sL 'http://localhost:1234/ecw-sftp-control?action=stop'

# Production
curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=stop'

# Response:
# {"status":"stopped","message":"ECW SFTP polling will stop within 2 seconds","ecw_sftp_stop":"true"}
```

Verify it stopped:
```bash
curl -sL 'http://localhost:1234/ecw-sftp-control?action=status'
# {"status":"info","ecw_sftp_stop":"true","message":"Polling is STOPPED"}
```

#### Step 3: Resume polling (when ready)

Just one curl — the loop never exited, it's just paused. Clearing the flag resumes it automatically:

```bash
# Local dev
curl -sL 'http://localhost:1234/ecw-sftp-control?action=start'

# Production
curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=start'

# Response:
# {"status":"started","message":"Stop flag cleared. Redeploy SFTP channel to resume polling.","ecw_sftp_stop":"false"}
```

Verify polling resumed:
```bash
curl -sL 'http://localhost:1234/ecw-sftp-control?action=status'
# {"status":"info","ecw_sftp_stop":"false","message":"Polling is ACTIVE"}
```

> **No redeploy needed.** The loop never exits — it just skips SFTP work while paused. When the flag is cleared, the loop resumes polling on the next cycle (within 60 seconds).

#### Quick Reference — Copy-Paste Commands

| Action | Local Dev | Production |
|--------|-----------|------------|
| **Check status** | `curl -sL 'http://localhost:1234/ecw-sftp-control?action=status'` | `curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=status'` |
| **Stop polling** | `curl -sL 'http://localhost:1234/ecw-sftp-control?action=stop'` | `curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=stop'` |
| **Resume polling** | `curl -sL 'http://localhost:1234/ecw-sftp-control?action=start'` | `curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=start'` |

### The Self-Loop in Detail

```
Deploy → pollOnStart fires script once
         │
         ▼
   ┌──────────────────────────────────────────────────────┐
   │  while (!isInterrupted())   ◄─────────────────────┐  │
   │                                                    │  │
   │  if (isPaused()) {                                 │  │
   │     log "PAUSED"                                   │  │
   │     sleep 60s → continue ──────────────────────────┘  │
   │  }                                                    │
   │                                                       │
   │  if (wasPaused) log "RESUMED"                         │
   │                                                       │
   │  1. Open SFTP session (JSch)                          │
   │  2. List /documents                                   │
   │  3. For each file:                                    │
   │     a. Skip if dir or hidden                          │
   │     b. Skip if mtime < 5s                             │
   │     c. Read file bytes                                │
   │     d. Parse filename                                 │
   │     e. Base64 encode                                  │
   │     f. Build MDM^T02 HL7                              │
   │     g. Send via MLLP                                  │
   │     h. Move to processed/ or error/                   │
   │  4. Close SFTP session                                │
   │  5. sleepChunked(60s) ────────────────────────────────┘
   │
   └── only exits on thread interrupt (channel delete/undeploy)
```

**Key behavior:** The loop **never exits** on pause. It just skips the SFTP work and sleeps. When the flag is cleared, it picks up polling on the next cycle automatically.

### isPaused() and isInterrupted() Logic

```javascript
// Checks globalMap flag — set by control channel via HTTP. Real-time, no caching.
function isPaused() {
    try {
        var flag = globalMap.get('ECW_SFTP_STOP');
        if (flag != null && ('' + flag) === 'true') return true;
    } catch(e) {}
    return false;
}

// Thread interrupt — set by Mirth when channel is deleted/undeployed.
// Only this causes the loop to actually exit.
function isInterrupted() {
    return java.lang.Thread.currentThread().isInterrupted();
}
```

### Control Channel Postprocessor Logic

```javascript
var params = sourceMap.get('parameters');  // MessageParameters object
var action = '' + params.getParameter('action');

if (action === 'stop') {
    globalMap.put('ECW_SFTP_STOP', 'true');
    // → SFTP channel sees this and pauses (skips SFTP work, keeps loop alive)
} else if (action === 'start') {
    globalMap.put('ECW_SFTP_STOP', 'false');
    // → SFTP channel sees this and resumes polling automatically
} else if (action === 'status') {
    // → Reads globalMap and returns current flag value
}
```

### Why globalMap (Not configurationMap or Other Approaches)

| Approach | Problem |
|----------|---------|
| `configurationMap` (REST API available) | **Cached at startup** — running scripts never see changes made via API |
| `globalChannelMap` | Channel-specific, cleared on redeploy, can't be set from another channel |
| Mirth `_stop` / `_undeploy` API | Doesn't work with self-looping threads (returns 204 but loop continues) |
| Delete channel + restart container | Works but requires Docker access — not available remotely on production |
| **`globalMap` + control channel** | **Real-time**, server-wide, readable by any channel, settable by any channel |

### Deploying Both Channels

Both channels must be deployed together. The control channel should always be running alongside the SFTP poller.

**Channel XML files:**
```
SFTP_eCW_Documents_to_OpenEMR.xml   ← Main SFTP poller (v4)
ECW_SFTP_Control.xml                ← HTTP kill switch (port 1234)
```

**Docker port requirement:** Port `1234` must be mapped on the OIE container for the control channel's HTTP Listener:
```yaml
# In OIE's docker-compose.yml, under the oie service ports:
- "1234:1234"
```

**Deploy both channels:**
```bash
# Login
curl -sk -X POST 'https://<OIE_HOST>:8443/api/users/_login' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -H 'X-Requested-With: XMLHttpRequest' \
  -c /tmp/oie_cookies.txt -d 'username=admin&password=admin'

# Import SFTP channel
curl -sk -X POST 'https://<OIE_HOST>:8443/api/channels' \
  -H 'Content-Type: application/xml' -H 'X-Requested-With: XMLHttpRequest' \
  -b /tmp/oie_cookies.txt \
  --data-binary '@SFTP_eCW_Documents_to_OpenEMR.xml'

# Import Control channel
curl -sk -X POST 'https://<OIE_HOST>:8443/api/channels' \
  -H 'Content-Type: application/xml' -H 'X-Requested-With: XMLHttpRequest' \
  -b /tmp/oie_cookies.txt \
  --data-binary '@ECW_SFTP_Control.xml'

# Deploy both (restart OIE to auto-deploy, or deploy individually)
docker restart oie
```

### v1 vs v4 Comparison

| Aspect | v1 (File Reader) | v4 (Self-Loop + Control Channel) |
|--------|-------------------|----------------------------------|
| **Source connector** | File Reader (SFTP scheme) | JavaScript Reader |
| **Poll mechanism** | Mirth's poll scheduler (broken) | `while()` loop with `sleepOrExit(60s)` |
| **Second poll fires?** | No — silently stalls | Yes — guaranteed by self-loop |
| **SFTP handling** | Mirth internal (stale connections) | Fresh JSch session per poll cycle |
| **Processing pipeline** | Source → Transformer → Destination (fragile) | All in one source script (self-contained) |
| **Stop mechanism** | Delete channel + restart container | HTTP call to control channel (production-safe) |
| **Stop response time** | Minutes (container restart) | Within 60 seconds (next loop cycle) |
| **Resume mechanism** | Redeploy channel | Single HTTP call — no redeploy needed |
| **Production-safe?** | No (requires Docker access) | Yes (HTTP call from anywhere) |
| **Channels required** | 1 | 2 (SFTP poller + control channel) |

---

## DEV/QA Deployment — Findings, Issues & Resolutions (2026-04-27)

This section documents all issues encountered during the first deployment to DEV and QA OIE servers, and the fixes applied. This is critical context for future work.

### Infrastructure Overview

| Server | IP | Role |
|--------|------|------|
| DEV OIE | `195.26.240.104` | Mirth Connect — runs SFTP poller + control channels |
| UAT OIE | `207.244.237.174` | Mirth Connect — runs SFTP poller + control channels |
| OpenEMR VM | `144.126.157.233` | Hosts BOTH dev + QA OpenEMR containers |
| SFTP Server | `195.26.254.231` | eCW document drop (`/documents` directory) |

### Environment-Specific Channel Files

Located in: `/Users/apple/Desktop/Archive 4/healthcare_setup/oie/channels/`

| File | MLLP Target | OIE Server |
|------|-------------|------------|
| `DEV_SFTP_eCW_Documents_to_OpenEMR.xml` | `dev-openemr.doctorsexpress.ky:6661` | 195.26.240.104 |
| `DEV_ECW_SFTP_Control.xml` | Port 1234 on OIE | 195.26.240.104 |
| `UAT_SFTP_eCW_Documents_to_OpenEMR.xml` | `uat-openemr.doctorsexpress.ky:6662` | 207.244.237.174 |
| `UAT_ECW_SFTP_Control.xml` | Port 1234 on OIE | 207.244.237.174 |

**Why different MLLP ports:** Both DEV and QA OpenEMR containers run on the same VM (144.126.157.233). Internal container port is always 6661, but host ports must differ: DEV=6661, QA=6662.

### Docker Compose Port Mappings (Committed to Git)

```yaml
# docker-compose.dev.yml (openemr-dev service)
ports:
  - 8301:80
  - 9301:443
  - 6661:6661    # MLLP listener

# docker-compose.qa.yml (openemr-qa service)
ports:
  - 8302:80
  - 9302:443
  - 6662:6661    # MLLP listener (different host port, same container port)
```

**CRITICAL:** These MUST be in git. GitHub Actions auto-deploy recreates containers from docker-compose — any manual port mapping added via `docker compose` is wiped on every push.

### Issue 1: OIE Channel Import Returns True But Channel Doesn't Persist

**Symptom:** `PUT /api/channels/{id}` returns `{"boolean":true}` (HTTP 200), but `GET /api/channels/{id}` returns 204 (not found).

**Cause:** Stale OIE DB cache. The Mirth database doesn't reflect the import until the DB container is restarted.

**Fix:** Follow the deployment flow:
1. Login to OIE admin API
2. Delete channel (if exists)
3. **Restart `oie_db` container** (clears DB cache)
4. Import channel via PUT
5. Deploy channel
6. Restart `oie` container

**Note on live servers:** We don't have Docker access to live OIE servers from local. Ask DevOps to restart `oie_db` if imports don't stick. On live servers, the import sometimes works without the restart — retry if needed.

### Issue 2: MLLP Connection Refused — Firewall

**Symptom:** OIE channel log shows:
```
MLLP result=DOWN — java.net.ConnectException: Connection refused
```

**Investigation:**
- `nc -zv 144.126.157.233 8301` → succeeded (Docker port, Apache always running)
- `nc -zv 144.126.157.233 6661` → connection refused
- `nc -zv localhost 6661` from the VM itself → succeeded
- `sudo ufw status` → inactive (no OS firewall)

**Root cause:** Cloud provider's firewall (Vultr security group) was blocking port 6661. The VM had no OS-level firewall (`ufw inactive`), Docker was binding on `0.0.0.0`, but the cloud-level firewall only allowed ports 80 and 443.

**Fix:** DevOps opened port 6661 and 6662 in the cloud provider's firewall/security group.

**Lesson:** When `nc -zv localhost PORT` works but `nc -zv PUBLIC_IP PORT` fails, and there's no OS firewall, check the **cloud provider's firewall** (separate from ufw/iptables).

### Issue 3: MLLP Listener Crash — Stale DB Connection + Infinite Recursion

**Symptom:** Port 6661 reachable from outside but connection refused. Docker port proxy was bound but the PHP listener process inside the container was dead.

**Root cause (found by DevOps):**
1. MLLP listener started, sat idle for 2 days
2. MySQL silently closed the connection after `wait_timeout` (default 8h)
3. First MDM message arrived → `sqlQuery()` at `receive_hl7_results.inc.php:836` failed
4. Error handler called `xlt()` (translation lookup) → `xlt()` also queries DB → also failed
5. `HelpfulDie()` called → tries `xlt()` again → **infinite recursion**
6. PHP hit 8MB stack limit → Fatal error → listener process died
7. Docker proxy stayed bound on host port, but upstream PHP was dead → "connection refused" from outside

**Stack trace:**
```
mllp_listener.php:283 → receive_hl7_results.inc.php:836 → sqlQuery() failed
→ xlt() (translation lookup) → xlt() also hit SQL failure → HelpfulDie()
→ which called xlt() again → infinite recursion
→ PHP hit 8MB stack limit → Fatal error → listener process died
```

**Fix (PR #28):** Three changes to `library/mllp_listener.php`:

1. **`mllp_ensure_db()`** — pings DB with `SELECT 1` before each message; if stale, closes and reconnects:
```php
function mllp_ensure_db()
{
    try {
        $db = $GLOBALS['adodb']['db'] ?? null;
        if ($db && method_exists($db, 'Execute')) {
            $result = @$db->Execute("SELECT 1");
            if ($result !== false) return;
        }
    } catch (\Throwable $e) {}

    mllp_log("  DB connection stale, reconnecting...");
    if (isset($GLOBALS['adodb']['db'])) @$GLOBALS['adodb']['db']->Close();
    require($GLOBALS['srcdir'] . '/sql_connect.php');
}
```

2. **Try-catch around dispatch** — one bad message returns ACK AE instead of killing the listener:
```php
try {
    $result = mllp_dispatch($hl7, $msg_type);
} catch (\Throwable $e) {
    mllp_log("  CAUGHT EXCEPTION: " . $e->getMessage());
    $result = ['error' => "Exception: " . $e->getMessage(), ...];
}
```

3. **`set_error_handler()`** — converts PHP errors to exceptions, breaking the `xlt()` → `HelpfulDie()` → `xlt()` infinite recursion:
```php
set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
}, E_ALL);
```

**Why it didn't happen locally:** Locally, testing was always quick — start listener, send message within seconds. The DB connection was fresh. On DEV, the listener sat idle for 2 days before the first message arrived.

### Issue 4: GitHub Actions Wipes Manual Docker Config

**Symptom:** DevOps manually added `6661:6661` port mapping via docker-compose, but every GitHub Actions deploy recreated the container without it.

**Fix (PR #29):** Committed the port mappings directly to `docker-compose.dev.yml` and `docker-compose.qa.yml` in git so deploys preserve them.

### Issue 5: MLLP Listener Dies on Container Restart

**Symptom:** The MLLP listener is a PHP CLI daemon started manually with `docker exec -d`. When the container is recreated (by GitHub Actions deploy or manual restart), the listener process is lost.

**Solution:** Systemd service on the host VM (recommended by DevOps):
```ini
# /etc/systemd/system/mllp-listener-dev.service
[Unit]
Description=OpenEMR MLLP Listener (dev)
After=docker.service
Requires=docker.service

[Service]
Type=simple
ExecStartPre=/bin/bash -c 'until docker inspect -f "{{.State.Running}}" openemr-dev-openemr-dev-1 2>/dev/null | grep -q true; do sleep 2; done'
ExecStart=/usr/bin/docker exec openemr-dev-openemr-dev-1 php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
Restart=always
RestartSec=10
StandardOutput=append:/var/log/mllp-listener-dev.log
StandardError=append:/var/log/mllp-listener-dev.log

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now mllp-listener-dev.service
sudo systemctl enable --now mllp-listener-qa.service
```

**Why systemd over cron:** Systemd restarts in 10 seconds vs cron's 60-second check interval. Systemd also provides proper logging via `journalctl` and handles container startup ordering via `After=docker.service`.

### OIE Channel Deployment Commands (Live Servers)

```bash
# Login (use for both DEV and UAT OIE)
curl -sk -X POST "https://<OIE_HOST>:8443/api/users/_login" \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -H "X-Requested-With: XMLHttpRequest" \
  -c /tmp/oie_cookies.txt \
  -d "username=admin&password=admin"

# Import channel (PUT for live servers, not POST)
curl -sk -X PUT "https://<OIE_HOST>:8443/api/channels/<CHANNEL_ID>" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  -b /tmp/oie_cookies.txt \
  --data-binary @<CHANNEL_FILE>.xml

# Deploy channel
curl -sk -X POST "https://<OIE_HOST>:8443/api/channels/<CHANNEL_ID>/_deploy" \
  -H "X-Requested-With: XMLHttpRequest" \
  -b /tmp/oie_cookies.txt
```

**Channel IDs:**
- SFTP poller: `sftp-ecw-docs-inbound-v4`
- Control channel: `ecw-sftp-control-v1`

**OIE hosts:**
- DEV: `195.26.240.104:8443`
- UAT: `207.244.237.174:8443`

### Kill Switch Commands (All Environments)

| Action | DEV OIE | UAT OIE |
|--------|---------|---------|
| **Status** | `curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=status'` | `curl -sL 'http://207.244.237.174:1234/ecw-sftp-control?action=status'` |
| **Stop** | `curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=stop'` | `curl -sL 'http://207.244.237.174:1234/ecw-sftp-control?action=stop'` |
| **Start** | `curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=start'` | `curl -sL 'http://207.244.237.174:1234/ecw-sftp-control?action=start'` |

### Connectivity Verification Commands

```bash
# Test MLLP ports from any machine
nc -zv dev-openemr.doctorsexpress.ky 6661 -w 5   # DEV MLLP
nc -zv uat-openemr.doctorsexpress.ky 6662 -w 5   # QA MLLP

# Test OIE control channel ports
nc -zv 195.26.240.104 1234 -w 5   # DEV OIE control
nc -zv 207.244.237.174 1234 -w 5   # UAT OIE control

# Test OIE admin API
nc -zv 195.26.240.104 8443 -w 5   # DEV OIE admin
nc -zv 207.244.237.174 8443 -w 5   # UAT OIE admin
```

### SFTP Test File Upload

```bash
# Create test PDF
echo "%PDF-1.4 Test document" > /tmp/test_ecw.pdf

# Upload with correct naming convention
sshpass -p '23Y32!!24@#11' sftp -o StrictHostKeyChecking=no nexgen_sftp@195.26.254.231 <<'EOF'
cd documents
put /tmp/test_ecw.pdf "Lab Report_2026-04-27_56112.pdf~56112-20260427180000.pdf"
EOF

# After ~60 seconds, check if processed
sshpass -p '23Y32!!24@#11' sftp -o StrictHostKeyChecking=no nexgen_sftp@195.26.254.231 <<'EOF'
cd documents
ls
cd processed
ls
EOF
```

### Remaining Setup Tasks

| Task | Who | Status |
|------|-----|--------|
| Enable `mllp_listener_enabled` global on QA | DevOps / Admin | Pending (needs QA branch merge first) |
| Merge dev into QA branch (PR #27) | Dev | Pending |
| Deploy OIE channels to UAT (207.244.237.174) | Dev | Pending (after QA OpenEMR is ready) |
| Set patient `pubpid` values to eCW account numbers | Admin | Pending (both DEV and QA) |
| Create document categories matching eCW types | Admin | Pending (both DEV and QA) |
| Open port 1234 on UAT OIE (207.244.237.174) | DevOps | Pending |
| Confirm eCW filename format with Sophia | Dev | Pending |

---

## DEV Deployment — Continued Testing & Bug Fixes (2026-04-28)

This section documents the second round of testing on DEV after PRs #28-#30 were merged, and the additional bugs discovered and fixed.

### Issue 6: Error Handler Crash Loop (`set_error_handler` + `stream_socket_accept`)

**Symptom:** MLLP listener starts, then immediately crashes in a loop every ~5 seconds. Log shows:

```
[2026-04-28 14:06:27] === OpenEMR MLLP Listener Started ===
[2026-04-28 14:06:27] Listening on port 6661
PHP Fatal error: Uncaught ErrorException: stream_socket_accept(): Accept failed: Operation timed out
  in /var/www/localhost/htdocs/openemr/library/mllp_listener.php:126
```

The listener restarts (via the `while true` loop in docker-compose), starts again, crashes 1 second later on the first `stream_socket_accept()` timeout, repeats forever.

**Root cause:** PR #28 added `set_error_handler()` that converts ALL PHP errors to exceptions:

```php
set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
}, E_ALL);
```

`stream_socket_accept($server, 1)` generates a PHP warning every 1 second when no client connects (normal behavior — it's a 1-second timeout). The error handler converted this harmless warning into a fatal exception, crashing the listener.

**Fix (PR #31 — merged):** Scope the error handler to only be active during message processing using a flag:

```php
$mllp_processing_message = false;

set_error_handler(function ($errno, $errstr, $errfile, $errline) use (&$mllp_processing_message) {
    if ($mllp_processing_message) {
        throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
    }
    return false;  // Use default PHP error handling outside message processing
}, E_ALL);
```

In the main loop:
```php
$mllp_processing_message = true;   // Before mllp_dispatch()
try {
    $result = mllp_dispatch($hl7, $msg_type);
} catch (\Throwable $e) {
    // ...
}
$mllp_processing_message = false;  // After try-catch
```

**Why it didn't happen locally:** Locally we were using the pre-PR#28 code without the `set_error_handler`. The `stream_socket_accept()` timeout was a silent warning (suppressed by `@` operator). PR #28's error handler changed the behavior.

**Lesson:** Never use a blanket `set_error_handler` that converts ALL errors to exceptions in a long-running daemon. Some PHP functions (like `stream_socket_accept`) intentionally generate warnings as part of normal operation.

### Issue 7: MDM PID-5 "Undefined Array Key 1" — ACK=AE Rejection

**Symptom:** Listener receives MDM, returns ACK=AE. Log shows:

```
[2026-04-28 14:06:53] Connection from 195.26.240.104:42728
[2026-04-28 14:06:53]   Received 430 bytes
[2026-04-28 14:06:53]   Message type: MDM^T02
[2026-04-28 14:06:53]   CAUGHT EXCEPTION: Undefined array key 1
[2026-04-28 14:06:53]   File: /var/www/localhost/htdocs/openemr/interface/orders/receive_hl7_results.inc.php:961
[2026-04-28 14:06:53]   Result: ERROR - Exception: Undefined array key 1
```

**Root cause:** The OIE channel builds the PID segment with an empty patient name field:

```
PID|1|56112|56112||||||||||||||
                  ^^ PID-5 is empty
```

At `receive_hl7_results.inc.php:961`:
```php
$tmp = explode($d2, $a[5]);   // explode on empty string → ['']
$in_lname = rhl7Text($tmp[0]); // '' — works (single element)
$in_fname = rhl7Text($tmp[1]); // UNDEFINED — array key 1 doesn't exist!
```

`explode('^', '')` returns `['']` (single element). `$tmp[1]` (first name) doesn't exist.

**Why it didn't fail locally:** Before PR #28, there was no `set_error_handler`. "Undefined array key" was a PHP notice/warning that was silently ignored. The code continued, patient matching succeeded by pubpid, and the document was stored. After PR #28's error handler, this notice became a fatal exception.

**Fix (PR #32 — merged):** Add null coalescing on all PID-5 name fields:

```php
$tmp = explode($d2, $a[5] ?? '');
$in_lname = rhl7Text($tmp[0] ?? '');
$in_fname = rhl7Text($tmp[1] ?? '');
$in_mname = rhl7Text($tmp[2] ?? '');
```

### End-to-End Test — SUCCESS (2026-04-28)

After merging PR #32, the full flow works:

```
[OIE Log]
Processing: Lab Report_2026-04-28_56112.pdf~56112-20260428143000.pdf
Account: 56112 | Category: Lab Report
MDM^T02 built — ctrl: ECW_SFTP_20260428143612_4418 | doc: 56112_20260428143000 | HL7 len: 376
MLLP ACK=AA — OpenEMR accepted
Processed 1 file(s). Sleeping 60s...
```

File moved to `processed/` automatically. Document stored in patient Testecw Testecw (56112) chart on DEV OpenEMR.

**Note on retry behavior:** The first MLLP attempt may show `result=DOWN — Connection refused` if the listener is in between restart cycles (the `timeout 4h` cycling). The channel retries on the next poll (60 seconds later) and succeeds. This is expected behavior.

### Category Name Underscore Issue (Known, Not Blocking)

The OIE channel extracts the category from the filename without replacing underscores:

```
Filename:  X-Ray_Reports_2026-04-28_56112.pdf
Extracted: X-Ray_Reports  (underscore)
OpenEMR:   X-Ray Reports  (space)
```

The SQL lookup `WHERE name = 'X-Ray_Reports'` won't match `X-Ray Reports`. The code falls back to the default MDM category (`gbl_mdm_category_name` global or `lab_results_category_name`).

**This is NOT blocking** — documents are still stored, just under the fallback category. To fix properly:
- **Option A:** Add `.replace(/_/g, ' ')` in the OIE channel JavaScript when extracting category name (requires channel redeployment)
- **Option B:** Add underscore-to-space fallback in `receive_hl7_results.inc.php` TXA-2 category lookup
- **Option C:** Create categories in OpenEMR with underscores to match exactly

### Issue 8: Document Files Owned by Root — Cannot View in OpenEMR (QA Only)

**Symptom:** Document accepted (ACK=AA), appears in patient chart, but clicking it shows:

```
The requested document is not present at the expected location on the filesystem
or there are not sufficient permissions to access it.
/var/www/localhost/htdocs/openemr/sites/default/documents/2/a1a71db3-0064-45e3-9efc-9f2f3558ca2d
```

**Root cause:** The MLLP listener runs as root (container entrypoint runs as root). Files created by the listener are owned by `root:root` with `drwx------` permissions. Apache (web server) runs as the `apache` user and cannot read them.

```
$ ls -la /var/www/localhost/htdocs/openemr/sites/default/documents/2/
drwx------    2 root     root          4096 Apr 28 15:48 .
drwxr-xr-x   16 apache   apache        4096 Apr 28 15:44 ..
-rw-r--r--    1 root     root           175 Apr 28 15:44 a1a71c40-...
-rw-r--r--    1 root     root        885403 Apr 28 15:48 a1a71db3-...
```

**Why DEV works but QA doesn't:** DEV had pre-existing document directories with correct ownership from earlier uploads through the web UI. QA was a fresher setup.

**Immediate fix:** Fix existing file ownership:
```bash
docker exec openemr-qa-openemr-qa-1 chown -R apache:apache /var/www/localhost/htdocs/openemr/sites/default/documents/
```

**Permanent fix (PR #33 — merged):** Run the MLLP listener as the `apache` user in QA docker-compose:

```yaml
# Before (runs as root):
timeout 4h php /var/www/localhost/htdocs/openemr/library/mllp_listener.php

# After (runs as apache):
su apache -s /bin/sh -c "timeout 4h php /var/www/localhost/htdocs/openemr/library/mllp_listener.php"
```

### QA/UAT OIE Channels Deployed (2026-04-28)

Both channels successfully imported and deployed to UAT OIE (`207.244.237.174`):

| Channel | ID | State | Target |
|---------|------|-------|--------|
| SFTP_eCW_Documents_to_OpenEMR | `sftp-ecw-docs-inbound-v4` | STARTED | `uat-openemr.doctorsexpress.ky:6662` |
| ECW_SFTP_Control | `ecw-sftp-control-v1` | STARTED | Port 1234 on OIE |

**QA End-to-End Test — SUCCESS:**

```
[UAT OIE Log — 2026-04-28 20:44:15]
Processing: Lab Report_2026-04-28_56112.pdf~56112-20260428150000.pdf
Account: 56112 | Category: Lab Report
MDM^T02 built — ctrl: ECW_SFTP_20260428154415_2614 | doc: 56112_20260428150000 | HL7 len: 376
MLLP ACK=AA — OpenEMR accepted
Processed 1 file(s). Sleeping 60s...
```

**Note:** Both DEV and UAT OIE channels poll the same SFTP directory (`/documents` on 195.26.254.231). When testing one environment, stop the other's channel to prevent race conditions:
- DEV: `curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=stop'`
- UAT: `curl -sL 'http://207.244.237.174:1234/ecw-sftp-control?action=start'`

### QA OpenEMR Configuration Done

| Setting | Value |
|---------|-------|
| Enable Inbound MLLP Listener | Checked |
| MLLP Listener Port | 6661 (container port — host maps 6662→6661) |
| MLLP Allowed Source IPs | Empty (accept all) |
| Patient pubpid 56112 | Set for Testecw Testecw |

### All PRs Created (Complete List)

| PR | Title | Status | Branch |
|----|-------|--------|--------|
| #27 | Merge dev into QA — SFTP eCW Documents inbound | Merged | dev → qa |
| #28 | fix: MLLP listener crash on stale DB connection | Merged | sftp-ecw-documents-inbound → dev |
| #29 | feat: add MLLP port mappings to dev and qa docker-compose | Merged | sftp-ecw-documents-inbound → dev |
| #30 | feat: auto-start MLLP listener on container boot | Merged | sftp-ecw-documents-inbound → dev |
| #31 | fix: MLLP listener crash loop — scope error handler | Merged | sftp-ecw-documents-inbound → dev |
| #32 | fix: MDM PID-5 undefined array key causing ACK=AE | Merged | sftp-ecw-documents-inbound → dev |
| #33 | fix: run MLLP listener as apache user on QA | Merged | sftp-ecw-documents-inbound → dev |
| #34 | Merge dev into QA — apache user fix | Merged | dev → qa |

### Current Status (2026-04-28 Evening)

#### DEV Environment

| Component | Status |
|-----------|--------|
| OIE SFTP channel (195.26.240.104) | STARTED |
| OIE Control channel (195.26.240.104) | STARTED |
| Port 6661 (cloud firewall) | Open |
| MLLP listener auto-start | Working |
| End-to-end test | **SUCCESS** — ACK=AA |
| Documents viewable | Yes |

#### QA/UAT Environment

| Component | Status |
|-----------|--------|
| OIE SFTP channel (207.244.237.174) | STARTED |
| OIE Control channel (207.244.237.174) | STARTED |
| Port 6662 (cloud firewall) | Open |
| MLLP listener auto-start | Working |
| End-to-end test | **SUCCESS** — ACK=AA |
| Documents viewable | Pending PR #34 merge (apache user fix) |
| OpenEMR globals configured | Done |
| Patient pubpid set (56112) | Done |

### Remaining Tasks

| Task | Who | Status |
|------|-----|--------|
| Fix category underscore→space mapping | Dev | Low priority — not blocking |
| Fix existing QA document ownership (`chown`) | DevOps (Umer) | Pending |
| Create document categories matching eCW types | Admin | Pending (both DEV and QA) |
| Confirm eCW filename format with Sophia | Dev | Pending |
| Map all eCW patient account numbers to pubpid | Admin | Pending (both DEV and QA) |
| Production deployment planning | Team | Future |

### Debugging Cheat Sheet

```bash
# ── DEV ──
docker exec openemr-dev-openemr-dev-1 tail -50 /var/log/mllp_listener.log
docker exec openemr-dev-openemr-dev-1 pgrep -f mllp_listener
docker exec openemr-dev-openemr-dev-1 netstat -tlnp | grep 6661
nc -zv dev-openemr.doctorsexpress.ky 6661 -w 5
docker exec openemr-dev-openemr-dev-1 pkill -f mllp_listener.php
curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=status'
curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=stop'
curl -sL 'http://195.26.240.104:1234/ecw-sftp-control?action=start'

# ── QA/UAT ──
docker exec openemr-qa-openemr-qa-1 tail -50 /var/log/mllp_listener.log
docker exec openemr-qa-openemr-qa-1 pgrep -f mllp_listener
docker exec openemr-qa-openemr-qa-1 netstat -tlnp | grep 6661
nc -zv uat-openemr.doctorsexpress.ky 6662 -w 5
docker exec openemr-qa-openemr-qa-1 pkill -f mllp_listener.php
curl -sL 'http://207.244.237.174:1234/ecw-sftp-control?action=status'
curl -sL 'http://207.244.237.174:1234/ecw-sftp-control?action=stop'
curl -sL 'http://207.244.237.174:1234/ecw-sftp-control?action=start'

# ── SFTP ──
sshpass -p '23Y32!!24@#11' sftp nexgen_sftp@195.26.254.231 <<< 'ls documents/'
sshpass -p '23Y32!!24@#11' sftp nexgen_sftp@195.26.254.231 <<< 'ls documents/processed/'
sshpass -p '23Y32!!24@#11' sftp nexgen_sftp@195.26.254.231 <<< 'ls documents/error/'
```
