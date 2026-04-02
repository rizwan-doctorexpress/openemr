# MLLP Inbound Listener - Implementation Documentation

**Ticket:** ECH-245
**Branch:** `feature/hl7-template-engine-ecw-integration-echelon-245`

---

## Overview

This feature adds an **inbound MLLP (Minimum Lower Layer Protocol) listener daemon** to OpenEMR, enabling it to **receive** HL7 messages from external systems like eClinicalWorks (eCW) via OIE/Mirth Connect.

Previously, OpenEMR only had **outbound** push capability (MDM, ADT, SIU, DFT). Inbound results required manual file polling through the web UI. The MLLP listener closes this gap by running as a long-lived PHP CLI process that accepts TCP connections on a configurable port (default **6661**), parses MLLP-framed HL7 messages, routes them to the appropriate handler, and returns HL7 ACK responses.

**Supported inbound message types:**

| Message Type | Description | Handler |
|---|---|---|
| ORU^R01 | Lab Results | `receive_hl7_results()` (existing) |
| MDM^T02/T04/T08 | Medical Documents | `receive_hl7_results()` (existing) |
| ADT^A04 | Patient Registration | `receive_hl7_adt()` (new) |
| ADT^A08 | Patient Demographics Update | `receive_hl7_adt()` (new) |
| SIU^S12 | New Appointment | `receive_hl7_siu()` (new) |
| SIU^S13 | Modify Appointment | `receive_hl7_siu()` (new) |
| SIU^S15 | Cancel Appointment | `receive_hl7_siu()` (new) |
| DFT^P03 | Billing Charges | `receive_hl7_dft()` (new) |

---

## Data Flow

### Overall Architecture

```
┌──────────────┐   HL7/MLLP    ┌──────────────┐   HL7/MLLP    ┌──────────────────────────┐
│              │──────────────>│              │──────────────>│  OpenEMR MLLP Listener   │
│     eCW      │  (Outbound    │     OIE      │  (Forwarded   │  (Port 6661)             │
│              │   Ports)      │  Mirth       │   to OpenEMR) │                          │
│              │<──────────────│  Channels    │<──────────────│  ACK Response            │
│     ACK      │               │              │               │                          │
└──────────────┘               └──────────────┘               └─────────────┬────────────┘
                                                                            │
                                                              Parse MSH-9 message type
                                                                            │
                                                  ┌─────────────────────────┼─────────────────────┐
                                                  │                         │                     │
                                                  v                         v                     v
                                        ┌──────────────┐        ┌──────────────┐       ┌──────────────┐
                                        │  ORU / MDM   │        │  ADT         │       │  SIU / DFT   │
                                        │  receive_    │        │  receive_    │       │  receive_    │
                                        │  hl7_results │        │  hl7_adt()   │       │  hl7_siu()   │
                                        │  ()          │        │              │       │  receive_    │
                                        │              │        │              │       │  hl7_dft()   │
                                        └──────────────┘        └──────────────┘       └──────────────┘
                                              │                       │                       │
                                              v                       v                       v
                                        Lab Results /           Patient Create /        Appointments /
                                        Documents               Update Demographics     Billing Charges
```

### eCW Outbound Interfaces (received by OpenEMR)

| eCW Port | Message Type | Description | OpenEMR Handler |
|---|---|---|---|
| 10003 | ORU^R01 | Lab Results | `receive_hl7_results()` |
| 10006 | ADT^A04/A08 | Patient Registration | `receive_hl7_adt()` |
| 10008 | SIU^S12/S13/S15 | Appointment Scheduling | `receive_hl7_siu()` |
| 10010 | DFT^P03 | Billing/Charges | `receive_hl7_dft()` |
| 10011 | ORU^R01 | Progress Notes | `receive_hl7_results()` |

All eCW outbound ports route through Mirth/OIE channels, which forward to OpenEMR's single MLLP listener on port **6661**.

---

## Step-by-Step Flow

### 1. MLLP Connection & Message Receipt

1. External system (Mirth) opens a TCP connection to OpenEMR port **6661**
2. Listener validates source IP against whitelist (if configured)
3. Sender transmits MLLP-framed message: `VT (0x0B)` + HL7 message + `FS (0x1C)` + `CR (0x0D)`
4. Listener strips MLLP framing, normalizes line endings to `\r`
5. Listener parses **MSH-9** to determine message type

### 2. Message Routing & Processing

6. Based on MSH-9, the message is dispatched to the appropriate handler:
   - **ORU / MDM** → `receive_hl7_results()` (existing parser handles lab results and documents)
   - **ADT** → `receive_hl7_adt()` (patient create/update)
   - **SIU** → `receive_hl7_siu()` (appointment create/update/cancel)
   - **DFT** → `receive_hl7_dft()` (billing charges)
7. Handler sets a **loop prevention flag** (e.g., `$GLOBALS['_adt_receiving_in_progress']`) to prevent outbound push listeners from re-sending received data back to eCW

### 3. ACK Response

8. On success: listener builds **ACK with MSA|AA** (Application Accept)
9. On error: listener builds **ACK with MSA|AE** (Application Error) with error text
10. ACK is MLLP-framed and sent back to the sender
11. Connection is closed
12. Activity is logged to OpenEMR audit trail (`mllp_receive` event)

---

## MLLP Protocol Details

### Framing

The MLLP protocol wraps HL7 messages in a simple frame:

```
┌─────┬──────────────────────┬─────┬─────┐
│ VT  │   HL7 Message Body   │ FS  │ CR  │
│0x0B │   (segments \r sep)  │0x1C │0x0D │
└─────┴──────────────────────┴─────┴─────┘
```

- **VT** (Vertical Tab, `0x0B`): Start of message marker
- **HL7 Message**: Segments separated by `\r` (carriage return)
- **FS** (File Separator, `0x1C`): End of message marker
- **CR** (Carriage Return, `0x0D`): Trailing byte after FS

### ACK Message Structure

```
MSH|^~\&|OPENEMR|FAC|SENDER_APP|SENDER_FAC|20260401120000||ACK|ACK20260401120000|P|2.3
MSA|AA|ORIGINAL_MSG_CTRL_ID
```

- **MSH**: Sender/receiver are swapped from the original message
- **MSA-1**: `AA` = Accepted, `AE` = Error, `AR` = Rejected
- **MSA-2**: Message Control ID from the original message's MSH-10
- **MSA-3**: Error text (only for AE/AR)

---

## Inbound Handler Details

### ADT Handler (`receive_hl7_adt`)

**Purpose:** Process ADT^A04 (patient registration) and ADT^A08 (demographics update) messages.

**Segments Parsed:**
- **MSH**: Message type, control ID
- **EVN**: Event type code (A04/A08)
- **PID**: Patient demographics

**PID Field Mapping:**

| PID Field | HL7 Position | OpenEMR Column |
|---|---|---|
| Patient ID | PID-3 | `pid` (for matching) |
| Patient Name | PID-5 | `lname`, `fname`, `mname` |
| Date of Birth | PID-7 | `DOB` |
| Sex | PID-8 | `sex` |
| Address | PID-11 | `street`, `city`, `state`, `postal_code` |
| Home Phone | PID-13 | `phone_home` |
| Business Phone | PID-14 | `phone_biz` |
| SSN | PID-19 | `ss` |

**Patient Matching Logic:**
1. Calls `match_patient()` from `receive_hl7_results.inc.php`
2. Matches by SSN + (fname + lname + DOB)
3. **Definite match** (pid > 0) → Update demographics
4. **No match** (pid = 0) → Create new patient
5. **Ambiguous** (pid = -1) → Create new patient with audit note for manual review

**Loop Prevention:** Sets `$GLOBALS['_adt_receiving_in_progress'] = true` to prevent `adt_push_listener.php` from sending ADT^A08 back to eCW.

---

### SIU Handler (`receive_hl7_siu`)

**Purpose:** Process SIU^S12 (new appointment), SIU^S13 (modify), SIU^S15 (cancel) messages.

**Segments Parsed:**
- **MSH**: Message type
- **SCH**: Schedule data (appointment ID, reason, timing, status)
- **PID**: Patient demographics (for matching)
- **AIG**: Provider assignment (NPI)
- **AIL**: Location/facility

**SCH Field Mapping:**

| SCH Field | HL7 Position | OpenEMR Column |
|---|---|---|
| Appointment ID (eCW) | SCH-1 | Stored in `pc_hometext` as `[eCW:ID]` |
| Reason | SCH-7 | `pc_hometext` |
| Timing (duration^start^end) | SCH-11 | `pc_duration`, `pc_eventDate`, `pc_startTime`, `pc_endTime` |
| Status | SCH-25 | `pc_apptstatus` |

**Provider Matching:** Looks up provider by NPI from AIG-3 in the `users` table.

**Event Handling:**
- **S12 (New):** Creates appointment in `openemr_postcalendar_events` with eCW cross-reference ID
- **S13 (Modify):** Finds existing appointment by eCW ID or patient+date, updates fields
- **S15 (Cancel):** Finds appointment, sets `pc_apptstatus = 'x'`

**Loop Prevention:** Sets `$GLOBALS['_siu_receiving_in_progress'] = true` to prevent SIU push listener from re-sending.

---

### DFT Handler (`receive_hl7_dft`)

**Purpose:** Process DFT^P03 (billing charge) messages with FT1 segments.

**Segments Parsed:**
- **MSH**: Message type
- **PID**: Patient demographics (for matching)
- **PV1**: Visit info (PV1-7 for provider NPI, PV1-19 for encounter ID)
- **FT1**: Financial transaction lines (one per charge)

**FT1 Field Mapping:**

| FT1 Field | HL7 Position | OpenEMR Column |
|---|---|---|
| Transaction Date | FT1-4 | `billing.date` |
| Transaction Code | FT1-7 | `billing.code`, `billing.code_text` |
| Units | FT1-8 | `billing.units` |
| Fee | FT1-10 | `billing.fee` |
| Modifier | FT1-16 | `billing.modifier` |
| Diagnosis Codes | FT1-19/25 | `billing.justify` |

**Encounter Handling:**
- If PV1-19 contains an encounter ID, looks it up; creates if not found
- If no encounter specified, creates a new encounter
- Registers encounter in `forms` table

**Loop Prevention:** Sets `$GLOBALS['_dft_receiving_in_progress'] = true` to prevent DFT push listener from re-sending.

---

## Files

### New Files

| File | Description |
|---|---|
| `library/mllp_listener.php` | MLLP daemon — TCP socket server, MLLP framing, message routing, ACK generation, audit logging |
| `library/mllp_inbound_handlers.inc.php` | Inbound handlers for ADT, SIU, DFT; shared HL7 segment parser and PID extractor |

### Modified Files

| File | Change |
|---|---|
| `library/globals.inc.php` | Added `mllp_listener_enabled`, `mllp_listener_port`, `mllp_listener_allowed_ips` settings |
| `docker/development-easy/docker-compose.yml` | Added port mapping `6661:6661` for MLLP listener |
| `library/adt_push_listener.php` | Added `_adt_receiving_in_progress` loop prevention guard |
| `library/siu_push_listener.php` | Added `_siu_receiving_in_progress` loop prevention guard (3 functions) |
| `library/dft_push_listener.php` | Added `_dft_receiving_in_progress` loop prevention guard |

### Existing Files Reused (No Changes)

| File | Reused Functionality |
|---|---|
| `interface/orders/receive_hl7_results.inc.php` | `receive_hl7_results()` for ORU/MDM parsing, `match_patient()` for patient lookup |
| `interface/orders/gen_hl7_order.inc.php` | MLLP framing pattern reference (`send_hl7_order()`) |

---

## Configuration

### Global Settings (Admin > Globals > Connectors)

| Setting | Type | Default | Description |
|---|---|---|---|
| `mllp_listener_enabled` | Boolean | Off | Master toggle for the MLLP listener daemon |
| `mllp_listener_port` | Text | `6661` | TCP port the daemon listens on |
| `mllp_listener_allowed_ips` | Text | (empty) | Comma-separated IP whitelist. Empty = allow all |

### Docker Port

The listener port must be exposed in `docker-compose.yml`:

```yaml
ports:
- 8300:80      # OpenEMR HTTP
- 9300:443     # OpenEMR HTTPS
- 6661:6661    # MLLP Listener
```

After modifying `docker-compose.yml`, recreate containers:
```bash
docker-compose down && docker-compose up -d
```

---

## Usage

### Starting the Listener

**Foreground** (see output in terminal):
```bash
docker exec development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
```

**Background** (detached):
```bash
docker exec -d development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/library/mllp_listener.php
```

### Stopping the Listener

```bash
docker exec development-easy-openemr-1 pkill -f mllp_listener.php
```

### Checking if Listener is Running

```bash
docker exec development-easy-openemr-1 ps aux | grep mllp_listener
```

### Console Output

When running in foreground, the listener logs all activity:

```
[2026-04-01 12:00:00] === OpenEMR MLLP Listener Started ===
[2026-04-01 12:00:00] Listening on port 6661
[2026-04-01 12:00:00] Allowed IPs: ALL (no restriction)
[2026-04-01 12:00:15] Connection from 172.17.0.3:54321
[2026-04-01 12:00:15]   Received 482 bytes
[2026-04-01 12:00:15]   Message type: ORU^R01
[2026-04-01 12:00:15]   Result: OK - ACK AA sent
[2026-04-01 12:01:03] Connection from 172.17.0.3:54322
[2026-04-01 12:01:03]   Received 315 bytes
[2026-04-01 12:01:03]   Message type: ADT^A04
[2026-04-01 12:01:03]   Result: OK - ACK AA sent
```

---

## Testing

### 1. Verify Listener is Running

```bash
docker exec development-easy-openemr-1 netstat -tlnp | grep 6661
```

### 2. Send Test ADT^A04 (Register Patient)

```bash
printf '\x0bMSH|^~\\&|ECW|ECWFAC|OPENEMR|FAC|20260401120000||ADT^A04|MSG001|P|2.3\rEVN|A04|20260401120000\rPID|1||99999||TESTPATIENT^MLLP^M||19900515|F|||123 Test St^^TestCity^CA^90210||5551234567||||||111-22-3333\x1c\x0d' | nc localhost 6661
```

Expected ACK: `MSA|AA|MSG001`
Verify: Search for patient "MLLP TESTPATIENT" in OpenEMR

### 3. Send Test ORU^R01 (Lab Result)

```bash
printf '\x0bMSH|^~\\&|ECW|ECWFAC|OPENEMR|FAC|20260401120000||ORU^R01|MSG002|P|2.3\rPID|1||99999||TESTPATIENT^MLLP||19900515|F\rOBR|1||ORD001|CBC^Complete Blood Count\rOBX|1|NM|WBC||7.5|10*3/uL|4.5-11.0|N\x1c\x0d' | nc localhost 6661
```

### 4. Send Test SIU^S12 (New Appointment)

```bash
printf '\x0bMSH|^~\\&|ECW|ECWFAC|OPENEMR|FAC|20260401120000||SIU^S12|MSG003|P|2.3\rSCH|ECW-5001||||||Annual Physical|5^Office Visit|||^^30^20260415090000^20260415093000\rPID|1||99999||TESTPATIENT^MLLP||19900515|F\rAIG|1||1234567890^SMITH^JANE\x1c\x0d' | nc localhost 6661
```

### 5. Send Test DFT^P03 (Billing Charge)

```bash
printf '\x0bMSH|^~\\&|ECW|ECWFAC|OPENEMR|FAC|20260401120000||DFT^P03|MSG004|P|2.3\rEVN|P03|20260401120000\rPID|1||99999||TESTPATIENT^MLLP||19900515|F\rPV1|1|O|||||1234567890^SMITH^JANE|||||||||||10001\rFT1|1|20260401|20260401|CG|99213^Office Visit Est||150.00|1\x1c\x0d' | nc localhost 6661
```

### 6. Check Audit Logs

Navigate to **Admin > Other > Logs** and filter by event type:
- `mllp_listener` — Daemon start/stop events
- `mllp_receive` — Individual message receipt events
- `mllp_adt_receive` — ADT handler outcomes
- `mllp_siu_receive` — SIU handler outcomes
- `mllp_dft_receive` — DFT handler outcomes

### 7. Verify Loop Prevention

1. Enable both ADT push (outbound) and MLLP listener (inbound)
2. Send an ADT^A04 message to the listener
3. Verify a new patient is created
4. Verify **no** ADT^A08 is pushed back outbound (check audit log for absence of `adt_patient_push`)

---

## Loop Prevention

When messages arrive inbound, the handlers set global flags to prevent outbound push listeners from re-sending the same data back to eCW, which would create an infinite loop:

| Inbound Handler | Flag Set | Outbound Listener Guarded |
|---|---|---|
| `receive_hl7_adt()` | `$GLOBALS['_adt_receiving_in_progress']` | `adt_push_listener.php` |
| `receive_hl7_siu()` | `$GLOBALS['_siu_receiving_in_progress']` | `siu_push_listener.php` |
| `receive_hl7_dft()` | `$GLOBALS['_dft_receiving_in_progress']` | `dft_push_listener.php` |
| `rhl7FlushMDM()` | `$GLOBALS['_mdm_receiving_in_progress']` | `mdm_push_listener.php` (existing) |

Each handler uses `try/finally` to ensure the flag is always reset, even on error.

---

## Mirth/OIE Channel Setup (Next Step)

After the MLLP listener is running, Mirth outbound channels need to be created for each eCW outbound port:

| Mirth Channel | eCW Source Port | Destination | Message Type |
|---|---|---|---|
| CH-I ORU Lab Results | 10003 | `openemr:6661` | ORU^R01 |
| CH-J ADT Patient Reg | 10006 | `openemr:6661` | ADT^A04/A08 |
| CH-K SIU Scheduling | 10008 | `openemr:6661` | SIU^S12/S13/S15 |
| CH-L DFT Billing | 10010 | `openemr:6661` | DFT^P03 |
| CH-M ORU Progress Notes | 10011 | `openemr:6661` | ORU^R01 |

Each channel:
- **Source**: MLLP Listener on the eCW outbound port
- **Destination**: MLLP Sender to `openemr:6661` (or `host.docker.internal:6661`)
- **Transformer**: Optional logging/filtering
- **Response**: Pass-through ACK from OpenEMR back to eCW
