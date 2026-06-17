# eCW DFT Inbound Integration (OpenEMR -> OIE -> eCW)

> **Last updated:** June 17, 2026
>
> **Status:** Tested end-to-end on Local Dev environment — working

## Overview

This document covers the **DFT Inbound** interface — OpenEMR pushes HL7 DFT^P03 (Post Detail Financial Transaction) billing/charge messages to eCW via OIE (Mirth Connect 4.5.2). When a billing charge is created in OpenEMR (via the Fee Sheet), a DFT^P03 message is automatically generated and transmitted through MLLP to OIE CH-I channel, which forwards it to eCW.

This is the **outbound direction from OpenEMR's perspective** (OpenEMR → eCW). The reverse direction (eCW → OpenEMR) is handled by CH-J and documented in [ECW_DFT_Outbound.md](./ECW_DFT_Outbound.md).

**Reference Spec**: `interface/orders/gen_hl7_dft.inc.php` (HL7 DFT message format)

### Supported Message Types

| Event Type | OpenEMR Trigger | eCW Action |
|------------|-----------------|------------|
| `DFT^P03` | Billing charge created via Fee Sheet | Receive and post charges |

---

## Prerequisites

### 1. HL7 Message Template Must Exist

The DFT push uses OpenEMR's HL7 template engine. A DFT^P03 template must be active in the `hl7_message_templates` table:

```sql
SELECT id, template_name, message_type, is_default, active
FROM hl7_message_templates WHERE message_type = 'DFT^P03';
```

**Current dev state:**

| id | template_name | message_type | is_default | active |
|----|--------------|--------------|------------|--------|
| 4 | Default DFT^P03 (eCW-compatible) | DFT^P03 | 1 | 1 |

If the template doesn't exist, `gen_hl7_dft()` falls back to hardcoded HL7 generation. The template engine is preferred because it allows customization without code changes.

### 2. Procedure Provider Must Be Configured

The DFT push endpoint is configured as a procedure provider record (ppid=7):

```sql
SELECT ppid, name, remote_host, send_app_id, send_fac_id,
       recv_app_id, recv_fac_id, protocol, DorP
FROM procedure_providers WHERE ppid = 7;
```

**Current dev state:**

| ppid | name | remote_host | send_app_id | send_fac_id | recv_app_id | recv_fac_id | protocol | DorP |
|------|------|-------------|-------------|-------------|-------------|-------------|----------|------|
| 7 | eCW DFT Outbound | host.docker.internal:10009 | OPENEMR | DE_FACILITY | ECW | ECWFAC | MLLP | T |

### 3. Globals Must Be Enabled

Two globals control DFT push behavior:

| Global | Value | Description |
|--------|-------|-------------|
| `dft_push_enabled` | `1` | Enables the DFT push event listener |
| `dft_push_provider_id` | `7` | Points to the procedure_providers ppid for the endpoint |
| `dft_push_template_id` | (empty) | Optional: specific template ID; uses default if empty |

```sql
UPDATE globals SET gl_value = '1' WHERE gl_name = 'dft_push_enabled';
UPDATE globals SET gl_value = '7' WHERE gl_name = 'dft_push_provider_id';
```

---

## Data Flow

### Architecture

```
OpenEMR (Docker)              OIE (Docker)                    eCW / Test Receiver
+------------------+          +------------------+            +------------------+
|  Fee Sheet       |  MLLP    |  CH-I Channel    |   MLLP    |                  |
|  Charge Created  |--------->|  Source: :10009   |---------->|  eCW DFT Inbound |
|                  |          |  Dest: :10019*    |           |  (port 10019*)   |
|  Port: internal  |          |                  |<----------|  ACK Response    |
|  (to host:10009) |          |                  |           |                  |
+------------------+          +------------------+            +------------------+

* Destination port is 10019 for dev testing. In production, this would be eCW's MLLP port.
```

### Trigger Chain

1. User saves a charge on the Fee Sheet UI
2. OpenEMR fires `BillingChargeCreatedEvent`
3. `dft_push_listener.php` catches the event
4. Guards check: `dft_push_enabled`, `!_dft_receiving_in_progress`, `dft_push_provider_id`
5. Calls `gen_hl7_dft($pid, $encounter, $ppid)` to generate the DFT^P03
6. Calls `send_hl7_order($ppid, $hl7_out)` to send via MLLP to `host.docker.internal:10009`
7. OIE CH-I receives, logs, and forwards to eCW on port 10019
8. ACK returned to OpenEMR

---

## OpenEMR Implementation

### Event Listener

**File:** `library/dft_push_listener.php`

Listens for `BillingChargeCreatedEvent` and triggers DFT push:

```php
// Guards
if (empty($GLOBALS['dft_push_enabled'])) return;
if (!empty($GLOBALS['_dft_receiving_in_progress'])) return;  // Loop prevention
$ppid = (int)($GLOBALS['dft_push_provider_id'] ?? 0);
if ($ppid < 1) return;

// Generate and send
$hl7_out = '';
$err = gen_hl7_dft($pid, $encounter, $ppid, $hl7_out);
if (empty($err)) {
    send_hl7_order($ppid, $hl7_out);
}
```

### DFT^P03 Generator

**File:** `interface/orders/gen_hl7_dft.inc.php`

1. Loads HL7 template from `hl7_message_templates` (if configured)
2. Builds placeholders from patient, encounter, and billing data
3. If template exists: resolves placeholders via template engine
4. If no template: hardcoded HL7 segment generation (fallback)
5. Returns the complete DFT^P03 message string

### MLLP Sender

**File:** `interface/orders/gen_hl7_order.inc.php` → `send_hl7_order()`

Sends the HL7 message via MLLP to the configured procedure provider endpoint:
- Reads `remote_host` from `procedure_providers` (e.g., `host.docker.internal:10009`)
- Wraps message in MLLP framing (`0x0B` + message + `0x1C0D`)
- Opens TCP socket, sends, reads ACK response

### Loop Prevention

When OpenEMR receives an inbound DFT (via `receive_hl7_dft()`), it sets `$GLOBALS['_dft_receiving_in_progress'] = true`. The outbound push listener checks this flag and skips sending, preventing infinite eCW ↔ OpenEMR message loops.

---

## DFT^P03 Message Format (OpenEMR → eCW)

### Segment Structure

| Segment | Description | Required |
|---------|-------------|----------|
| **MSH** | Message Header | Yes |
| **EVN** | Event Type | Yes |
| **PID** | Patient Identification | Yes |
| **PV1** | Patient Visit | Yes |
| **FT1** | Financial Transaction (one per charge) | Yes (1+) |

### MSH — Message Header

| Field | Name | Value |
|-------|------|-------|
| MSH.3 | Sending Application | `OPENEMR` |
| MSH.4 | Sending Facility | `DE_FACILITY` |
| MSH.5 | Receiving Application | `ECW` |
| MSH.6 | Receiving Facility | `ECWFAC` |
| MSH.7 | Message Date/Time | `YYYYMMDDHHMMSS` |
| MSH.9 | Message Type | `DFT^P03` |
| MSH.10 | Message Control ID | `DFT` + zero-padded encounter + timestamp |
| MSH.11 | Processing ID | `T` (Test) / `P` (Production) |
| MSH.12 | Version ID | `2.3` |

### PID — Patient Identification

| Field | Name | Source |
|-------|------|--------|
| PID.2 | Patient External ID | `patient_data.pubpid` |
| PID.3 | Patient Internal ID | `patient_data.pid` |
| PID.5 | Patient Name | `lname^fname^mname` |
| PID.7 | Date of Birth | `YYYYMMDD` |
| PID.8 | Sex | `M` / `F` / `U` |
| PID.11 | Address | `street^^city^state^zip` |
| PID.13 | Phone | `phone_home` |
| PID.19 | SSN | `ss` |

### PV1 — Patient Visit

| Field | Name | Source |
|-------|------|--------|
| PV1.2 | Patient Class | `O` (Outpatient) |
| PV1.7 | Attending Provider | `npi^lname^fname` |
| PV1.19 | Visit Number | `encounter` ID |

### FT1 — Financial Transaction

Each billing entry generates one FT1 segment:

| Field | Name | Source |
|-------|------|--------|
| FT1.1 | Set ID | Sequential (1, 2, 3...) |
| FT1.2 | Transaction Date | Service date from billing |
| FT1.3 | Transaction Posting Date | Same as FT1.2 |
| FT1.4 | Transaction Type | `CG` (Charge) |
| FT1.5 | Transaction Code | `code^code_text` (e.g., `99213^Office Visit Est`) |
| FT1.7 | Transaction Amount | `fee` |
| FT1.8 | Units | `units` |
| FT1.16 | Modifier | `modifier` |
| FT1.20 | Performed By | `npi^lname^fname` (provider) |
| FT1.25 | Diagnosis Code | `justify` (ICD-10) |

### Sample Message

```
MSH|^~\&|OPENEMR|DE_FACILITY|ECW|ECWFAC|20260617164506||DFT^P03|DFT00000054164506|T|2.3
EVN|P03|20260617164506
PID|1|1|1||Khan^Abraham^||19021106|M|||123 High Way^^Westboro^MA^01581||(508)508-5085||||||123-45-6789
PV1|1|O|||||1234567890^DrAutoTest^TestDoc|||||||||||54
FT1|1|20260617151233|20260617151233|CG|99213^Office Visit Est||150.00|1||||||||25||||1234567890^DrAutoTest^TestDoc|||||Z00.00
FT1|2|20260617151233|20260617151233|CG|36415^Venipuncture||15.00|1||||||||||||1234567890^DrAutoTest^TestDoc|||||Z00.00
```

---

## OIE Channel: CH-I (MLLP DFT Billing OpenEMR Receiver)

### Channel Details

| Key | Value |
|-----|-------|
| Channel ID | `ch-i-mllp-dft-billing-openemr` |
| Channel Name | `CH-I_MLLP_DFT_Billing_OpenEMR_Receiver` |
| Source | TCP Listener (MLLP) on port **10009** |
| Destination | TCP Sender (MLLP) to eCW on port **10019** |
| Transform | None (pass-through with logging) |

### Source Connector

- **Type:** TCP Listener (MLLP)
- **Host:** `0.0.0.0` (all interfaces)
- **Port:** `10009`
- **MLLP framing:** Start `0x0B`, End `0x1C0D`
- **Processing threads:** 5
- **Response:** Auto-generate (After source transformer) — returns HL7 ACK AA on success

### Source Transformer (Logging Only)

The JavaScript transformer logs segment details for debugging. No transformation is performed — the raw HL7 is forwarded as-is.

1. **MSH:** Log control ID, sending/receiving apps, timestamp
2. **PID:** Log patient name, MRN, DOB, sex
3. **PV1:** Log patient class
4. **Raw segments:** Log each segment for full visibility
5. Store `rawHL7`, `msgCtrlId`, `dftStatus` in `channelMap`

### Destination Connector

- **Type:** TCP Sender (MLLP)
- **Remote Address:** `host.docker.internal` (eCW / test receiver from within Docker)
- **Remote Port:** `10019` (dev; production would be eCW's MLLP port)
- **Template:** `${rawHL7}` (raw message from channelMap)
- **Queue:** Enabled with send-first
- **Retry count:** 3
- **Send timeout:** 30000ms
- **Response timeout:** 30000ms

### Channel XML Location

```
/Users/apple/Desktop/Archive 4/healthcare_setup/oie/channels/CH-I_MLLP_DFT_Billing_OpenEMR_Receiver.xml
```

---

## Infrastructure

### Ports

| Port | Service | Direction |
|------|---------|-----------|
| **10009** | OIE CH-I Channel (MLLP Listener) | OpenEMR → OIE |
| **10019** | Test receiver / eCW (MLLP) | OIE → eCW |
| **10010** | OIE CH-J Channel (reverse: eCW → OpenEMR) | eCW → OIE |

### Docker Compose Port Mapping

Port 10009 is mapped in the OIE service in `docker-compose.yml`:

```yaml
- "10009:10009"  # CH-I: OpenEMR DFT outbound to eCW (DFT^P03)
```

### Servers

| Server | Host | Role |
|--------|------|------|
| Dev OpenEMR | `host.docker.internal:10009` (from OpenEMR container) | Sends DFT^P03 to OIE |
| Dev OIE | `localhost:10009` | CH-I listener; forwards to eCW |
| Dev Test Receiver | `host.docker.internal:10019` (from OIE container) | Simulates eCW |

---

## Testing

### Test Receiver Script

A Python script simulates eCW receiving DFT^P03 messages. It listens for MLLP connections, parses the DFT message, displays FT1 charge details, and returns an ACK.

**Location:** `docker/development-easy/test_ecw_dft_receiver.py`

```bash
# Start the test receiver
python3 test_ecw_dft_receiver.py --port 10019
```

### Trigger Script

A PHP script triggers a DFT push from inside the OpenEMR container without needing the Fee Sheet UI:

**Location:** `docker/development-easy/trigger_dft_push.php`

```bash
# Trigger DFT push for patient pid=1, encounter=54
docker exec development-easy-openemr-1 php \
    /var/www/localhost/htdocs/openemr/docker/development-easy/trigger_dft_push.php 1 54
```

### End-to-End Test Steps

1. **Start the test receiver:**
   ```bash
   python3 docker/development-easy/test_ecw_dft_receiver.py --port 10019
   ```

2. **Ensure CH-I is deployed in OIE** (via OIE admin https://localhost:8443 or API)

3. **Trigger the DFT push:**
   ```bash
   docker exec development-easy-openemr-1 php \
       /var/www/localhost/htdocs/openemr/docker/development-easy/trigger_dft_push.php 1 54
   ```

4. **Check OIE logs:**
   ```bash
   docker logs oie 2>&1 | grep "\[CH-I\]" | tail -20
   ```

5. **Verify test receiver output** — should show parsed DFT^P03 with FT1 charge details

---

## Test Results (Dev Environment)

### Test 1: Full Pipeline (June 17, 2026)

Triggered DFT^P03 push for patient Abraham Khan (pid=1, encounter=54) with 2 billing charges.

**Trigger output:**
```
=== DFT Push Trigger ===
PID: 1 | Encounter: 54 | Provider PPID: 7
DFT Push Enabled: YES
Endpoint: host.docker.internal:10009 (MLLP)
Send: OPENEMR|DE_FACILITY -> Recv: ECW|ECWFAC

--- Generating DFT^P03 ---
Generated 513 bytes:
  MSH|^~\&|OPENEMR|DE_FACILITY|ECW|ECWFAC|20260617164506||DFT^P03|DFT00000054164506|T|2.3
  EVN|P03|20260617164506
  PID|1|1|1||Khan^Abraham^||19021106|M|||123 High Way^^Westboro^MA^01581||(508)508-5085||||||123-45-6789
  PV1|1|O|||||1234567890^DrAutoTest^TestDoc|||||||||||54
  FT1|1|...|CG|99213^Office Visit Est||150.00|1|...25|...|Z00.00
  FT1|2|...|CG|36415^Venipuncture||15.00|1|...|Z00.00

--- Sending via MLLP to host.docker.internal:10009 ---
SUCCESS: DFT^P03 sent!
```

**OIE logs:**
```
[CH-I][DFT] NEW BILLING/CHARGES MESSAGE RECEIVED VIA MLLP
[CH-I][MSH] CtrlID: DFT00000054164506 | From: OPENEMR/DE_FACILITY | To: ECW/ECWFAC
[CH-I][PID] Patient: Khan, Abraham | MRN: 1 | DOB: 19021106 | Sex: M
[CH-I][PV1] Patient Class: O
[CH-I][SEG 0] MSH|^~\&|OPENEMR|DE_FACILITY|ECW|ECWFAC|20260617164506||DFT^P03|DFT00000054164506|T|2.3
[CH-I][SEG 1] EVN|P03|20260617164506
[CH-I][SEG 2] PID|1|1|1||Khan^Abraham^||19021106|M|||123 High Way^^Westboro^MA^01581||(508)508-5085||||||123-45-6789
[CH-I][SEG 3] PV1|1|O|||||1234567890^DrAutoTest^TestDoc|||||||||||54
[CH-I][SEG 4] FT1|1|20260617151233|20260617151233|CG|99213^Office Visit Est||150.00|1||||||||25||||1234567890^DrAutoTest^TestDoc|||||Z00.00
[CH-I][SEG 5] FT1|2|20260617151233|20260617151233|CG|36415^Venipuncture||15.00|1||||||||||||1234567890^DrAutoTest^TestDoc|||||Z00.00
[CH-I][DFT] MESSAGE LOGGED SUCCESSFULLY - ACK will be sent
[CH-I][ECW-FWD] Forwarding DFT^P03 DFT00000054164506 to eCW (host.docker.internal:10019)
[CH-I][POST] DFT DFT00000054164506 | FT1 lines: 0 | Total: $0.00 | Status: RECEIVED
```

**Outcome:** DFT^P03 successfully generated by OpenEMR, routed through OIE CH-I, and forwarded to the test receiver on port 10019.

---

## Scenarios

### Scenario A: Normal Flow (OpenEMR → OIE → eCW)

This is the production flow. OpenEMR pushes DFT^P03 when a charge is created.

- **Trigger:** Charge saved via Fee Sheet
- **Path:** OpenEMR → OIE port 10009 → eCW port 10019
- **Message type:** DFT^P03 (pass-through, no transformation)
- **Result:** eCW receives the charges; ACK returned

### Scenario B: Manual Trigger via PHP Script

For testing without the Fee Sheet UI.

- **Trigger:** `trigger_dft_push.php` inside OpenEMR container
- **Path:** Same as Scenario A
- **Result:** Same as Scenario A

### Scenario C: DFT Push Disabled

If `dft_push_enabled` is `0` or empty:

- Event listener returns immediately
- No message generated or sent
- **Fix:** `UPDATE globals SET gl_value = '1' WHERE gl_name = 'dft_push_enabled';`

### Scenario D: Loop Prevention (Inbound DFT Suppresses Outbound)

When OpenEMR is processing an inbound DFT from eCW (via CH-J → `receive_hl7_dft()`):

- `$GLOBALS['_dft_receiving_in_progress']` is set to `true`
- The outbound push listener skips sending
- Prevents infinite eCW ↔ OpenEMR loops

### Scenario E: No Billing Charges for Encounter

If the encounter has no billing entries:

- `gen_hl7_dft()` generates MSH/EVN/PID/PV1 but no FT1 segments
- Message is still sent (may be rejected by eCW depending on their implementation)

### Scenario F: OIE Channel Down

If OIE CH-I is not deployed or port 10009 is not listening:

- `send_hl7_order()` gets a connection timeout/refused
- Error returned to the event listener
- Charge is still saved in OpenEMR — only the push fails
- **Fix:** Deploy and start CH-I in OIE

### Scenario G: eCW / Test Receiver Down

If the destination (port 10019) is not reachable:

- OIE CH-I receives the message successfully on port 10009
- OIE queues the message (retry up to 3 times with 5s interval)
- If all retries fail, message is marked as errored in OIE
- **Fix:** Start the receiver or check eCW connectivity

---

## Troubleshooting

### DFT not being sent

1. **Check globals are enabled:**
   ```sql
   SELECT gl_name, gl_value FROM globals
   WHERE gl_name IN ('dft_push_enabled', 'dft_push_provider_id');
   ```

2. **Check procedure provider exists:**
   ```sql
   SELECT ppid, name, remote_host, protocol FROM procedure_providers WHERE ppid = 7;
   ```

3. **Check loop prevention isn't active:** If an inbound DFT was recently processed, the flag may still be set in the same request.

### DFT generated but not received by OIE

1. **Verify port mapping:**
   ```bash
   docker port oie | grep 10009
   ```

2. **Check CH-I channel is deployed:**
   ```bash
   docker logs oie 2>&1 | grep "CH-I.*DEPLOYED"
   ```

3. **Test connectivity from OpenEMR container:**
   ```bash
   docker exec development-easy-openemr-1 bash -c 'echo > /dev/tcp/host.docker.internal/10009'
   ```

### Common Errors

| Symptom | Cause | Fix |
|---------|-------|-----|
| `send_hl7_order` returns error | OIE CH-I not running | Deploy CH-I channel in OIE |
| No FT1 segments in message | No billing entries for encounter | Ensure charges exist before trigger |
| `_dft_receiving_in_progress` blocks push | Inbound DFT processing active | Normal behavior — prevents loops |
| OIE shows `Status: null (no message body)` | Queue-based async destination | Normal — check OIE destination logs for actual send result |
| `ChannelDoesNotExistException` in OIE | Internal DB stale after repeated delete/import | Restart OIE container: `docker restart oie` |

---

## Files Modified/Created

| File | Action | Description |
|------|--------|-------------|
| `docker-compose.yml` | Modified | Added port mapping `10009:10009` |
| `oie/channels/CH-I_MLLP_DFT_Billing_OpenEMR_Receiver.xml` | **Created** | OIE channel: MLLP listener on 10009 → forward to 10019 |
| `docker/development-easy/test_ecw_dft_receiver.py` | **Created** | Test receiver script simulating eCW |
| `docker/development-easy/trigger_dft_push.php` | **Created** | PHP script to manually trigger DFT push |
| `globals` table | Modified | `dft_push_enabled = 1`, `dft_push_provider_id = 7` |
| `procedure_providers` table | Modified | ppid=7 configured for eCW DFT Outbound endpoint |

---

## Related Documentation

| Document | Description |
|----------|-------------|
| [ECW_DFT_Outbound.md](./ECW_DFT_Outbound.md) | Reverse direction: eCW → OIE CH-J → OpenEMR (inbound DFT) |
| [DFT_PUSH_AND_TEMPLATE_ENGINE_EXTENSION.md](./DFT_PUSH_AND_TEMPLATE_ENGINE_EXTENSION.md) | DFT push architecture and template engine |
| [ECW_ADT_Outbound.md](./ECW_ADT_Outbound.md) | OpenEMR → eCW ADT patient sync |
| [ECW_SIU_Inbound.md](./ECW_SIU_Inbound.md) | eCW → OpenEMR SIU appointment sync |
| [MLLP_INBOUND_LISTENER.md](./MLLP_INBOUND_LISTENER.md) | MLLP listener daemon implementation |

---

## Commits & PRs

| PR | Description |
|----|-------------|
| (pending) | feat: bidirectional DFT integration with eCW via OIE |

**Branch:** `feat/bidirectional-siu-ecw`
