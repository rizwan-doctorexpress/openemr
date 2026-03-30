# Lab Orders Push - MLLP & WHTTP Protocol Support

## Overview

This feature adds **MLLP (Minimal Lower Layer Protocol)** and **WHTTP (Webhook HTTP)** transmission protocols to OpenEMR's procedure order system. Previously, OpenEMR could only generate HL7 ORM^O01 order messages and save them to the filesystem (`DL` protocol) or submit via SFTP. This adds real-time push capability to send orders directly to integration engines (OIE/Mirth Connect) or external EHR systems (eCW) over the network.

---

## Data Flow

```
OpenEMR                           OIE                          eCW
┌──────────────┐    MLLP/TCP     ┌──────────────┐   MLLP/TCP  ┌──────────────┐
│ Procedure    │───────────────> │ CH-D Lab     │────────────>│ eCW Lab      │
│ Order Form   │  ORM^O01 HL7   │ Orders       │  ORM^O01    │ Orders       │
│              │<───────────────│ (port 6661)  │<────────────│ Receiver     │
│              │   ACK^O01      │              │  ACK^O01    │              │
└──────────────┘                └──────────────┘             └──────────────┘
```

---

## Changes Made

### Modified Files

#### 1. `interface/orders/gen_hl7_order.inc.php`

**Primary change** - Added two new protocol implementations to `send_hl7_order()`:

**MLLP Protocol** (lines 539-623):
- Raw TCP socket connection with MLLP framing (`\x0b` + message + `\x1c\x0d`)
- Parses `Remote Host` field as `host:port` format
- 30-second connection and read timeout
- Reads and validates ACK response (checks MSA segment for AA/AE/AR)
- Returns error on rejection (AE, AR, CR, CE codes)

**WHTTP Protocol** (lines 624-665):
- HTTP POST via GuzzleHttp Client
- Parses `Remote Host` field as full URL (`http://host:port/path`)
- Content-Type: `x-application/hl7-v2+er7`
- Optional HTTP Basic Auth using procedure provider login/password
- Validates HTTP response status code (2xx = success)

**Other changes**:
- Added `use GuzzleHttp\Client;` import
- Added optional `$audit_event_type` parameter to `send_hl7_order()` (backward compatible, defaults to `'proc_order_xmit'`)
- Fixed DL protocol guard to not catch MLLP/WHTTP when `orders_path` is empty
- Added null coalescing for `$_SESSION['authUser']` and `$_SESSION['authProvider']`

#### 2. `interface/forms/procedure_order/common.php`

- Added `MLLP` and `WHTTP` to the protocol dropdown options in the procedure order form

#### 3. `interface/orders/procedure_provider_edit.php`

- Added `MLLP` and `WHTTP` to the protocol dropdown in the procedure provider configuration page
- These options appear alongside existing protocols (DL, SFTP, FS)

### New Files

#### 4. `docker/development-easy/test_mllp_send.php`

Standalone test script to send a sample ORM^O01 HL7 message via MLLP to any endpoint.

```bash
# Usage (from inside OpenEMR container or host):
php test_mllp_send.php [host] [port]
php test_mllp_send.php host.docker.internal 6661
```

---

## MLLP Protocol Details

### Framing

MLLP wraps HL7 messages in a simple envelope:

```
\x0B (VT - Start Block)
  <HL7 Message Content>
\x1C (FS - End Block)
\x0D (CR - Carriage Return)
```

### Configuration

In the Procedure Provider settings, set:
- **Protocol**: `MLLP`
- **Remote Host**: `host:port` (e.g., `host.docker.internal:6661`)

### ACK Handling

After sending, the implementation reads the MLLP-framed ACK response and checks the MSA segment:
- `AA` (Application Accept) → Success
- `AE` (Application Error) → Returns error with rejection message
- `AR` (Application Reject) → Returns error with rejection message

---

## WHTTP Protocol Details

### Configuration

In the Procedure Provider settings, set:
- **Protocol**: `WHTTP`
- **Remote Host**: Full URL (e.g., `http://host.docker.internal:8080/api/hl7`)
- **Login/Password**: Optional HTTP Basic Auth credentials

### Request Format

```
POST <url> HTTP/1.1
Content-Type: x-application/hl7-v2+er7
Accept: application/hl7-v2
Authorization: Basic <base64> (if login/password set)

MSH|^~\&|...
PID|...
ORC|...
OBR|...
```

---

## Configuration Guide

### 1. Create a Procedure Provider

Go to **Procedures > Providers > Add New**:

| Field | MLLP Example | WHTTP Example |
|-------|-------------|---------------|
| Name | `OIE Lab Orders (MLLP)` | `OIE Lab Orders (HTTP)` |
| Protocol | `MLLP` | `WHTTP` |
| Remote Host | `host.docker.internal:6661` | `http://host.docker.internal:8080/api/hl7` |
| Sending App | `OpenEMR` | `OpenEMR` |
| Sending Facility | `DoctorsExpress` | `DoctorsExpress` |
| Receiving App | `OIE` | `OIE` |
| Receiving Facility | `eCW` | `eCW` |
| DorP | `P` | `P` |

### 2. Create a Procedure Order

1. Open a patient chart
2. Go to **Procedures > New Order**
3. Select the lab and test
4. Click **Send Order**
5. The HL7 ORM^O01 message is sent via the configured protocol

---

## Testing

### Test with MLLP Script

```bash
# Send a sample ORM^O01 to OIE:
php docker/development-easy/test_mllp_send.php host.docker.internal 6661
```

### Test with Mock eCW Server

```bash
# Start mock server (in healthcare_setup/scripts/):
python3 mock_ecw_mllp_server.py

# Then send an order from OpenEMR or use the test script
```

### Verify in OIE

```bash
# Check OIE logs for received lab orders:
docker logs oie 2>&1 | grep "\[CH-D\]"
```

---

## Troubleshooting

### MLLP connection failed
- Verify the host:port is correct and the listener is running
- For Docker: use `host.docker.internal` (not `localhost`) for cross-stack communication
- Check firewall/port accessibility

### MLLP ACK indicates rejection
- Check the MSA segment in the ACK for details
- Common causes: malformed HL7, missing required fields, patient not found on receiving system

### Webhook returned error HTTP 4xx/5xx
- Verify the URL is correct and the endpoint is running
- Check if Basic Auth credentials are needed
- Review the response body for error details
