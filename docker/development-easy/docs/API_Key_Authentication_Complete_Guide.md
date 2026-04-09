# API Key Authentication — Complete Technical Guide

## Table of Contents

1. [Overview](#overview)
2. [Architecture](#architecture)
3. [Part A: OpenEMR Changes](#part-a-openemr-changes)
   - [Database Schema](#1-database-schema)
   - [Upgrade Migration](#2-upgrade-migration)
   - [Procedure Provider UI](#3-procedure-provider-ui)
   - [HL7 Generators (MSH-8 Injection)](#4-hl7-generators-msh-8-injection)
   - [Webhook HTTP Header](#5-webhook-http-header)
   - [Template Engine Placeholders](#6-template-engine-placeholders)
4. [Part B: OIE Channel Changes — MLLP Channels](#part-b-oie-channel-changes--mllp-channels)
   - [How MLLP Auth Works](#how-mllp-api-key-auth-works)
   - [CH-E Implementation (Reference)](#ch-e-implementation-reference-channel)
   - [Preprocessor Script](#preprocessor-script)
   - [Transformer Validation (Flag Pattern)](#transformer-validation-flag-pattern)
   - [MSH-8 Stripping](#msh-8-stripping-before-forwarding)
   - [Postprocessor Logging](#postprocessor-logging)
5. [Part C: OIE Channel Changes — HTTP/FHIR Channels](#part-c-oie-channel-changes--httpfhir-channels)
   - [Source Filter Approach](#source-filter-approach)
   - [FHIR Listener vs HTTP Listener](#fhir-listener-vs-http-listener)
6. [OIE Configuration Map Setup](#oie-configuration-map-setup)
7. [How to Add API Key Auth to a New Channel](#how-to-add-api-key-auth-to-a-new-channel)
8. [Channel Deployment Flow](#channel-deployment-flow)
9. [Testing Procedures](#testing-procedures)
10. [Mirth 4.5.2 Gotchas (Critical)](#mirth-452-gotchas-critical)
11. [Files Changed Summary](#files-changed-summary)
12. [Troubleshooting](#troubleshooting)

---

## Overview

OpenEMR sends outbound HL7 messages to OIE (Mirth Connect 4.5.2) channels via two transport protocols:

- **MLLP** (Minimal Lower Layer Protocol) — used for HL7v2 messages (ORM, ADT, SIU, DFT, MDM)
- **WHTTP** (Webhook/HTTP POST) — used for FHIR and document uploads

API key authentication ensures that OIE channels only accept messages from authorized OpenEMR instances. The key is configured per **Procedure Provider** in OpenEMR, and each OIE channel validates it before processing.

### Two Authentication Mechanisms

| Transport | Where Key Goes | How OIE Validates |
|-----------|---------------|-------------------|
| **MLLP** | HL7 `MSH-8` (Security field) | Preprocessor + Transformer |
| **WHTTP** | `X-API-Key` HTTP header | Source Filter |

---

## Architecture

```
┌─────────────┐    MLLP (key in MSH-8)     ┌─────────────────────┐
│  OpenEMR    │ ─────────────────────────→  │  OIE MLLP Channel   │
│             │                             │  1. Preprocessor     │──→ reject
│  Procedure  │                             │  2. Transformer      │──→ reject + strip
│  Provider   │                             │  3. Forward to eCW   │
│  (api_key)  │    HTTP (X-API-Key header)  ├─────────────────────┤
│             │ ─────────────────────────→  │  OIE HTTP Channel   │
│             │                             │  Source Filter       │──→ reject
└─────────────┘                             └─────────────────────┘
```

---

## Part A: OpenEMR Changes

### 1. Database Schema

Two columns added to `procedure_providers` table:

**File:** `sql/database.sql` (lines 9383-9384)

```sql
`api_key_name`  varchar(255) NOT NULL DEFAULT '' COMMENT 'API key header/field name (e.g. X-API-Key)',
`api_key_value` varchar(255) NOT NULL DEFAULT '' COMMENT 'API key secret value',
```

- **`api_key_name`** — The HTTP header name used for WHTTP transport (e.g., `X-API-Key`). Not used for MLLP.
- **`api_key_value`** — The secret key value. Used for both MLLP (placed in MSH-8) and WHTTP (placed in HTTP header).

### 2. Upgrade Migration

**File:** `sql/7_0_2-to-7_0_3_upgrade.sql` (lines 350-355)

```sql
#IfMissingColumn procedure_providers api_key_name
ALTER TABLE `procedure_providers`
  ADD `api_key_name` varchar(255) NOT NULL DEFAULT ''
  COMMENT 'API key header/field name (e.g. X-API-Key)' AFTER `password`;
#EndIf

#IfMissingColumn procedure_providers api_key_value
ALTER TABLE `procedure_providers`
  ADD `api_key_value` varchar(255) NOT NULL DEFAULT ''
  COMMENT 'API key secret value' AFTER `api_key_name`;
#EndIf
```

### 3. Procedure Provider UI

**File:** `interface/orders/procedure_provider_edit.php`

**Save logic** (lines 129-130) — persists form values:
```php
"api_key_name = "  . invalue('form_api_key_name')  . ", " .
"api_key_value = " . invalue('form_api_key_value') . ", " .
```

**Form fields** (lines 434-451) — between the Login/Password section and Remote Host:
```php
<label class="col-form-label" for="form_api_key_name">
  <?php echo xlt('API Key'); ?>:
</label>
<input type='text' name='form_api_key_name' id='form_api_key_name'
       maxlength='255'
       value='<?php echo attr($row['api_key_name'] ?? ''); ?>'
       placeholder='<?php echo xla('Enter Key Name'); ?>'
       class='form-control' />
<input type='text' name='form_api_key_value' id='form_api_key_value'
       maxlength='255'
       value='<?php echo attr($row['api_key_value'] ?? ''); ?>'
       placeholder='<?php echo xla('Enter Key Value'); ?>'
       class='form-control' />
```

**Help text** explains:
- Key Name = HTTP header name for Webhook (e.g., `X-API-Key`)
- Key Value = the secret
- MLLP: value goes in MSH-8
- WHTTP: value goes as HTTP header

### 4. HL7 Generators (MSH-8 Injection)

Every HL7 message generator places the API key value into **MSH-8 (Security field)**:

| File | Line | Message Type |
|------|------|-------------|
| `interface/orders/gen_hl7_order.inc.php` | 228 | ORM^O01 (Lab Orders) |
| `interface/orders/gen_hl7_adt.inc.php` | 83 | ADT^A04 (Patient Registration) |
| `interface/orders/gen_hl7_siu.inc.php` | 120 | SIU^S12 (Scheduling) |
| `interface/orders/gen_hl7_dft.inc.php` | 130 | DFT^P03 (Billing/Financial) |

**Pattern used in all files:**
```php
// Before (empty MSH-8):
$d1 .                                      // MSH-8: Security

// After (API key in MSH-8):
$d1 . ($pprow['api_key_value'] ?? '') .    // MSH-8: Security (API Key)
```

The variable name differs by file (`$pprow`, `$porow`) but the pattern is identical. If no API key is configured, MSH-8 remains empty — fully backward compatible.

### 5. Webhook HTTP Header

**File:** `interface/orders/gen_hl7_order.inc.php` (lines 654-657)

For WHTTP (HTTP POST) delivery, the API key is sent as a custom HTTP header:

```php
if (!empty($pprow['api_key_value'])) {
    $headerName = !empty($pprow['api_key_name']) ? $pprow['api_key_name'] : 'X-API-Key';
    $options['headers'][$headerName] = $pprow['api_key_value'];
}
```

- Uses the configured `api_key_name` as the header name
- Falls back to `X-API-Key` if no name is configured
- Only adds the header if a key value exists

### 6. Template Engine Placeholders

**File:** `library/hl7_template_engine.inc.php`

Two placeholders available in all HL7 templates:

```php
'{pp.api_key_name}'  => $pprow['api_key_name'] ?? '',
'{pp.api_key_value}' => $pprow['api_key_value'] ?? '',
```

These are registered in every placeholder builder function (ORM, ADT, SIU, DFT, MDM) at lines 108, 214, 292, 422, 500, 644.

**Template usage example:**
```
MSH|^~\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{now}|{pp.api_key_value}|MDM^T02|{msg_id}|{pp.DorP}|2.3
```

---

## Part B: OIE Channel Changes — MLLP Channels

### How MLLP API Key Auth Works

MLLP channels receive raw HL7v2 messages over TCP. There are no HTTP headers — the API key is embedded inside the HL7 message itself in `MSH-8` (the Security field).

The validation happens at **three levels** for defense-in-depth:

```
Message arrives via MLLP
  │
  ▼
┌──────────────────────────┐
│ 1. PREPROCESSOR          │  Parses raw string, checks MSH-8
│    return null → drop    │  First line of defense
└──────────┬───────────────┘
           │ (if preprocessor returns message)
           ▼
┌──────────────────────────┐
│ 2. TRANSFORMER           │  Checks MSH-8 via parsed msg object
│    _apiValid flag        │  Second line of defense
│    destinationSet.removeAll() │  Prevents forwarding
│    Strips MSH-8 key     │  Cleans message before forwarding
└──────────┬───────────────┘
           │ (if _apiValid)
           ▼
┌──────────────────────────┐
│ 3. POSTPROCESSOR         │  Logs final status
│    Status: REJECTED or OK│
└──────────────────────────┘
```

### CH-E Implementation (Reference Channel)

**Channel:** `CH-E_MLLP_MDM_Documents_OpenEMR_Receiver`
**Channel ID:** `ch-e-mllp-mdm-docs-openemr`
**Port:** `6671`
**Config Map Key:** `fhir_channel_api_key`

This is the reference implementation. All future MLLP channels should follow this pattern.

### Preprocessor Script

The preprocessor runs on the **raw message string** before Mirth parses it into XML. It's the first defense layer.

```javascript
// Validate API key in MSH-8 before processing
var rawStr = '' + message;
var firstSeg = rawStr.split('\r')[0];
var mshFields = firstSeg.split('|');
var msh8 = (mshFields.length > 7) ? mshFields[7] : '';
var expected = '' + configurationMap.get('fhir_channel_api_key');

logger.info('[CH-E][PRE] MSH-8 API key check: "' + msh8 + '"');

if (msh8.length > 0 && msh8 === expected) {
    logger.info('[CH-E][PRE] API key valid');
    return message;
}

logger.warn('[CH-E][PRE] REJECTED - invalid/missing API key in MSH-8');
return null;
```

**Key points:**
- Splits raw string by `\r` to get MSH segment, then by `|` to get fields
- MSH field indices: `MSH|^~\&|SendApp|SendFac|RecvApp|RecvFac|DateTime|Security|MsgType|...`
  - Index 0 = `MSH`, Index 7 = Security (MSH-8)
- `return null` tells Mirth to drop the message
- `configurationMap.get()` reads from OIE's global Configuration Map

**XML escaping required:**
- `&&` → `&amp;&amp;`
- `>` is OK as-is in this context

### Transformer Validation (Flag Pattern)

**CRITICAL:** Mirth 4.5.2 compiles the source filter and transformer into a **single combined function** (`doFilter()` + `doTransform()`). This means:

- You **CANNOT** use `return;` inside the transformer try block — causes `'try' without 'catch' or 'finally'` compilation error
- You **CANNOT** add a second `try/catch` block — same error
- You **MUST** use a flag-based pattern to conditionally skip processing

**The Flag Pattern:**

```javascript
try {
    // ===== API KEY VALIDATION (add at top of existing try block) =====
    var msh8Key = '' + msg['MSH']['MSH.8']['MSH.8.1'].toString();
    var expectedKey = '' + configurationMap.get('fhir_channel_api_key');
    var _apiValid = (msh8Key.length > 0 && msh8Key === expectedKey);

    if (!_apiValid) {
        logger.warn('[CH-E] REJECTED in transformer - invalid API key in MSH-8: "' + msh8Key + '"');
        destinationSet.removeAll();   // Prevent forwarding to ANY destination
        channelMap.put('docStatus', 'REJECTED');
    }

    if (_apiValid) {
    // ===== ALL EXISTING TRANSFORMER LOGIC GOES HERE (indented) =====

    var msgType = msg['MSH']['MSH.9']['MSH.9.1'].toString();
    // ... entire existing transformer code ...

    // ===== MSH-8 STRIPPING (add at end, before closing brace) =====
    // Strip API key from MSH-8 before forwarding to eCW
    var forwardMsg = '' + channelMap.get('rawHL7');
    var fwdSegs = forwardMsg.split('\r');
    if (fwdSegs.length > 0 && fwdSegs[0].indexOf('MSH') === 0) {
        var flds = fwdSegs[0].split('|');
        if (flds.length > 7 && flds[7].length > 0) {
            logger.info('[CH-E] Stripping API key from MSH-8 before forwarding');
            flds[7] = '';
            fwdSegs[0] = flds.join('|');
            channelMap.put('rawHL7', fwdSegs.join('\r'));
        }
    }

    } // end if (_apiValid)

} catch(e) {
    logger.error('[CH-E][ERROR] Failed to process: ' + e);
    channelMap.put('docStatus', 'ERROR');
}
```

**What `destinationSet.removeAll()` does:**
- Removes all destinations from the message's routing set
- The message will NOT be sent to any destination connector
- The postprocessor still runs (for logging)
- An ACK is still sent back to the sender (but the message goes nowhere)

### MSH-8 Stripping Before Forwarding

After validation passes, the API key must be **removed** from MSH-8 before the message is forwarded to the downstream system (e.g., eCW). The downstream system should never see the key.

```javascript
var forwardMsg = '' + channelMap.get('rawHL7');
var fwdSegs = forwardMsg.split('\r');
if (fwdSegs.length > 0 && fwdSegs[0].indexOf('MSH') === 0) {
    var flds = fwdSegs[0].split('|');
    if (flds.length > 7 && flds[7].length > 0) {
        logger.info('[CH-E] Stripping API key from MSH-8: "' + flds[7] + '"');
        flds[7] = '';
        fwdSegs[0] = flds.join('|');
        channelMap.put('rawHL7', fwdSegs.join('\r'));
        logger.info('[CH-E] MSH-8 stripped - forwarding clean message');
    }
}
```

**Note:** This assumes the destination connector reads from `channelMap.get('rawHL7')` as its outbound template. If your channel uses `msg` directly, you'd modify the parsed XML instead:
```javascript
msg['MSH']['MSH.8']['MSH.8.1'] = '';
```

### Postprocessor Logging

```javascript
var status = '' + (channelMap.get('docStatus') || 'UNKNOWN');
var ctrlId = '' + (channelMap.get('msgCtrlId') || '?');
var isRepl = (channelMap.get('isReplacement') === 'true');
var uuid   = '' + (channelMap.get('docUniqueId') || '');
var action = isRepl ? 'T10->T02 REPLACE' : 'T02 NEW';
logger.info('[CH-E][POST] MDM ' + ctrlId + ' | Action: ' + action
    + ' | UUID: ' + uuid + ' | Status: ' + status);
return;
```

For rejected messages, `docStatus` = `REJECTED` and `msgCtrlId` = `?` (since transformer skipped parsing).

---

## Part C: OIE Channel Changes — HTTP/FHIR Channels

### Source Filter Approach

HTTP and FHIR Listener channels receive the API key as an HTTP header (`X-API-Key`). Validation uses a **Source Filter** (not preprocessor/transformer).

A Source Filter `return false` cleanly rejects the message before it hits any transformer or destination.

### FHIR Listener vs HTTP Listener

Headers are accessed **differently** depending on the listener type. This is the most common mistake.

| Feature | FHIR Listener | HTTP Listener |
|---------|--------------|---------------|
| sourceMap key | `requestHeaders` | `headers` |
| Java type | `CaseInsensitiveMap` | `HttpMessageHeaders` |
| Access method | `.get('key')` → List | `.getHeader('key')` → String |
| Extract value | `.get('key').get(0)` | `.getHeader('key')` |
| Case sensitive | No | No |

**FHIR Listener filter:**
```javascript
var expectedKey = configurationMap.get('fhir_channel_api_key');
var requestHeaders = sourceMap.get('requestHeaders');
var apiKey = '';
if (requestHeaders != null) {
    var vals = requestHeaders.get('x-api-key');
    if (vals != null && vals.size() > 0) {
        apiKey = '' + vals.get(0);
    }
}
if (apiKey !== '' && apiKey === ('' + expectedKey)) {
    return true;
} else {
    logger.warn('[CHANNEL] Rejected - invalid/missing API key');
    responseMap.put('d1', ResponseFactory.getErrorResponse(
        JSON.stringify({resourceType:'OperationOutcome',issue:[{severity:'error',code:'security',diagnostics:'Invalid or missing API key'}]}),
        true, 'application/fhir+json'));
    return false;
}
```

**HTTP Listener filter:**
```javascript
var expectedKey = configurationMap.get('fhir_channel_api_key');
var headers = sourceMap.get('headers');
var apiKey = '';
if (headers != null) {
    try {
        var v = headers.getHeader('X-API-Key');
        if (v != null) apiKey = '' + v;
    } catch(e) {}
}
if (apiKey !== '' && apiKey === ('' + expectedKey)) {
    return true;
} else {
    logger.warn('[CHANNEL] Rejected - invalid/missing API key');
    responseMap.put('d1', ResponseFactory.getErrorResponse(
        '{"error":"Invalid or missing API key"}', true, 'application/json'));
    return false;
}
```

### XML Placement for Source Filter

The filter goes between `</transformer>` and `<transportName>` in the `<sourceConnector>`:

```xml
<sourceConnector version="4.5.2">
  <properties>...</properties>
  <transformer>...</transformer>

  <!-- SOURCE FILTER GOES HERE -->
  <filter version="4.5.2">
    <elements>
      <com.mirth.connect.plugins.javascriptrule.JavaScriptRule version="4.5.2">
        <name>API Key Authentication</name>
        <sequenceNumber>0</sequenceNumber>
        <enabled>true</enabled>
        <script>
// ... filter JavaScript here (with XML escaping) ...
        </script>
      </com.mirth.connect.plugins.javascriptrule.JavaScriptRule>
    </elements>
  </filter>

  <transportName>HTTP Listener</transportName>
  <mode>SOURCE</mode>
</sourceConnector>
```

If the XML has `<filter version="4.5.2"/>` (self-closing), replace it with the full block.

---

## OIE Configuration Map Setup

The API key is stored in OIE's global **Configuration Map** so it can be changed without modifying channel code.

### Setting the Key

1. Open Mirth Connect Administrator (`https://localhost:8443`)
2. Go to **Settings** > **Configuration Map**
3. Add entry:
   - **Key:** `fhir_channel_api_key`
   - **Value:** `pmp-fhir-xK9mNqR7sLwJ4hYcB3n`
4. Click **Save**

### Accessing in Channel JavaScript

```javascript
var expectedKey = configurationMap.get('fhir_channel_api_key');
```

All channels share the same config map key. To use different keys per channel, use different config map key names.

---

## How to Add API Key Auth to a New Channel

### For MLLP Channels (step by step)

1. **Identify the existing preprocessor** in the channel XML (`<preprocessingScript>`)

2. **Replace the preprocessor** with the API key validation script:
   ```xml
   <preprocessingScript>
   var rawStr = '' + message;
   var firstSeg = rawStr.split('\r')[0];
   var mshFields = firstSeg.split('|');
   var msh8 = (mshFields.length &gt; 7) ? mshFields[7] : '';
   var expected = '' + configurationMap.get('fhir_channel_api_key');
   logger.info('[YOUR-CHANNEL][PRE] MSH-8 API key check: "' + msh8 + '"');
   if (msh8.length &gt; 0 &amp;&amp; msh8 === expected) {
       logger.info('[YOUR-CHANNEL][PRE] API key valid');
       return message;
   }
   logger.warn('[YOUR-CHANNEL][PRE] REJECTED - invalid/missing API key');
   return null;
   </preprocessingScript>
   ```

3. **Add the flag pattern to the transformer** — locate the `<script>` inside the source transformer's `<com.mirth.connect.plugins.javascriptstep.JavaScriptStep>`:

   a. Find the opening `try {`

   b. Add right after `try {`:
   ```javascript
       // Validate API key in MSH-8
       var msh8Key = '' + msg['MSH']['MSH.8']['MSH.8.1'].toString();
       var expectedKey = '' + configurationMap.get('fhir_channel_api_key');
       var _apiValid = (msh8Key.length > 0 && msh8Key === expectedKey);
       if (!_apiValid) {
           logger.warn('[YOUR-CHANNEL] REJECTED in transformer');
           destinationSet.removeAll();
           channelMap.put('docStatus', 'REJECTED');
       }

       if (_apiValid) {
   ```

   c. Find the `} catch(e) {` line

   d. Add right before it:
   ```javascript
       // Strip API key from MSH-8 before forwarding
       // (adapt variable name to match how your channel stores the outbound message)
       msg['MSH']['MSH.8']['MSH.8.1'] = '';

       } // end if (_apiValid)
   ```

4. **XML-escape** the JavaScript: `&&` → `&amp;&amp;`, `<` → `&lt;`

5. **Deploy** using the standard flow (see next section)

6. **Test** all three cases (valid key, wrong key, no key)

### For HTTP/FHIR Channels (step by step)

1. **Determine listener type** — check `<transportName>` in the XML

2. **Add the Source Filter** between `</transformer>` and `<transportName>` (see XML structure above)

3. **Choose the correct header access pattern** (FHIR vs HTTP)

4. **XML-escape** the JavaScript

5. **Deploy and test**

---

## Channel Deployment Flow

**CRITICAL:** Always follow this exact sequence. Skipping steps causes stale DB connections and silent failures.

```bash
# 1. Login to OIE
curl -sk -c /tmp/oie_cookies.txt \
  -X POST https://localhost:8443/api/users/_login \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d "username=admin&password=admin"

# 2. Delete existing channel
curl -sk -b /tmp/oie_cookies.txt \
  -X DELETE "https://localhost:8443/api/channels/CHANNEL-ID" \
  -H "X-Requested-With: XMLHttpRequest"

# 3. Restart oie_db (clears postgres cache)
docker restart oie_db
sleep 5

# 4. Restart oie (reconnects to clean DB)
docker restart oie
sleep 15

# 5. Re-login (session expired after restart)
curl -sk -c /tmp/oie_cookies.txt \
  -X POST https://localhost:8443/api/users/_login \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d "username=admin&password=admin"

# 6. Import updated channel XML
curl -sk -b /tmp/oie_cookies.txt \
  -X POST "https://localhost:8443/api/channels" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d @/path/to/your/channel.xml

# 7. Deploy the channel
curl -sk -b /tmp/oie_cookies.txt \
  -X POST "https://localhost:8443/api/channels/_deploy" \
  -H "Content-Type: application/xml" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d "<set><string>CHANNEL-ID</string></set>"

# 8. Verify channel is running
curl -sk -b /tmp/oie_cookies.txt \
  -X GET "https://localhost:8443/api/channels/statuses" \
  -H "X-Requested-With: XMLHttpRequest"
```

**Common pitfalls:**
- Deploy API requires `Content-Type: application/xml` with `<set><string>channelId</string></set>` body — NOT JSON
- Login uses `Content-Type: application/x-www-form-urlencoded` — NOT `application/xml`
- Always include `-H "X-Requested-With: XMLHttpRequest"` on every API call
- If deploy returns 204 but channel doesn't appear in statuses, do the full delete → restart oie_db → restart oie → re-import → deploy cycle

---

## Testing Procedures

### Testing MLLP Channels

**Valid API key (should be accepted):**
```bash
printf '\x0bMSH|^~\\&|OpenEMR|Facility|eCW|eCW_Fac|20260409|pmp-fhir-xK9mNqR7sLwJ4hYcB3n|MDM^T02|TEST-001|P|2.3\rEVN|T02|20260409\rPID|1|1|1||Doe^John||19800101|M\rPV1|1|O\rTXA|1|Clinical Document||20260409|1234^Smith^Jane||||||||DOC-001\rOBX|1|TX|1234^Test||Test content\r\x1c\r' | nc -w10 localhost 6671
```

**Wrong API key (should be rejected):**
```bash
printf '\x0bMSH|^~\\&|OpenEMR|Facility|eCW|eCW_Fac|20260409|WRONG-KEY|MDM^T02|TEST-002|P|2.3\rEVN|T02|20260409\rPID|1|1|1||Doe^John||19800101|M\rPV1|1|O\rTXA|1|Clinical Document||20260409|1234^Smith^Jane||||||||DOC-002\rOBX|1|TX|1234^Test||Test content\r\x1c\r' | nc -w10 localhost 6671
```

**No API key (should be rejected):**
```bash
printf '\x0bMSH|^~\\&|OpenEMR|Facility|eCW|eCW_Fac|20260409||MDM^T02|TEST-003|P|2.3\rEVN|T02|20260409\rPID|1|1|1||Doe^John||19800101|M\rPV1|1|O\rTXA|1|Clinical Document||20260409|1234^Smith^Jane||||||||DOC-003\rOBX|1|TX|1234^Test||Test content\r\x1c\r' | nc -w10 localhost 6671
```

**Check logs:**
```bash
docker logs oie --tail 30 2>&1 | grep -i "ch-e\|PRE\|REJECT\|strip\|DEST"
```

**Expected log output for valid key:**
```
[CH-E][PRE] MSH-8 API key check: "pmp-fhir-xK9mNqR7sLwJ4hYcB3n"
[CH-E][PRE] API key valid
[CH-E][MDM] NEW DOCUMENT (T02) RECEIVED VIA MLLP
[CH-E] Stripping API key from MSH-8 before forwarding
[CH-E] MSH-8 stripped - forwarding clean message to eCW
[CH-E][DEST] MDM T02 (new) Document TEST-001 forwarding to eCW
[CH-E][POST] MDM TEST-001 | Action: T02 NEW | UUID: DOC-001 | Status: OK
```

**Expected log output for invalid/missing key:**
```
[CH-E][PRE] MSH-8 API key check: "WRONG-KEY"
[CH-E][PRE] REJECTED - invalid/missing API key in MSH-8
[CH-E] REJECTED in transformer - invalid API key in MSH-8: "WRONG-KEY"
[CH-E][POST] MDM ? | Action: T02 NEW | UUID:  | Status: REJECTED
```

### Testing HTTP/FHIR Channels

```bash
# Valid key
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" http://localhost:7069/fhir/Patient

# Wrong key
curl -s -H "X-API-Key: wrong-key" http://localhost:7069/fhir/Patient

# No key
curl -s http://localhost:7069/fhir/Patient
```

---

## Mirth 4.5.2 Gotchas (Critical)

These are hard-won lessons from debugging. **Read before modifying any channel.**

### 1. No `return;` in Transformer Try Blocks

Mirth compiles the source filter and transformer into a **single combined JavaScript function**. Using `return;` inside a transformer step's `try` block produces:

```
'try' without 'catch' or 'finally'
```

**Wrong:**
```javascript
try {
    if (!valid) {
        return;  // BREAKS COMPILATION
    }
    // ... rest of code ...
} catch(e) { ... }
```

**Right (flag pattern):**
```javascript
try {
    var _apiValid = (check...);
    if (!_apiValid) {
        destinationSet.removeAll();
    }
    if (_apiValid) {
        // ... rest of code ...
    } // end if
} catch(e) { ... }
```

### 2. No Second Try/Catch Block

Adding a second `try/catch` block inside the transformer also causes the same compilation error. Keep everything in a single `try/catch`.

### 3. XML Escaping in Channel XML

Inside `<script>` tags (NOT CDATA-wrapped):
- `&&` must be `&amp;&amp;`
- `<` must be `&lt;` (in comparisons)
- `>` is OK as-is
- `"` is OK as-is

### 4. Deploy API Format

The deploy endpoint requires XML format, not JSON:

```bash
# WRONG - returns 500 with StAXSource error
curl -X POST .../api/channels/_deploy \
  -H "Content-Type: application/json" \
  -d '["channel-id"]'

# RIGHT
curl -X POST .../api/channels/_deploy \
  -H "Content-Type: application/xml" \
  -d '<set><string>channel-id</string></set>'
```

### 5. Preprocessor `return null` May Not Fully Block

In some channel configurations, `return null` in the preprocessor doesn't fully prevent the message from reaching the transformer. That's why we use **defense-in-depth**: preprocessor + transformer flag pattern.

### 6. Silent Deploy Failures

Deploy API can return 204 (success) but the channel doesn't actually start. This happens when the postgres DB has stale/corrupted channel data. Fix: full nuclear cycle (delete → restart oie_db → restart oie → re-import → deploy).

### 7. ResponseFactory.getErrorResponse() Type Issues

In HTTP/FHIR channels, `ResponseFactory.getErrorResponse()` can produce String headers that cause `ClassCastException` in some configurations. If you hit this, use `<responseHeaders class="linked-hash-map" />` (empty headers) in the channel XML.

---

## Files Changed Summary

### OpenEMR (7 files)

| File | Change |
|------|--------|
| `sql/database.sql` | Added `api_key_name` and `api_key_value` columns to `procedure_providers` |
| `sql/7_0_2-to-7_0_3_upgrade.sql` | Migration to add columns |
| `interface/orders/procedure_provider_edit.php` | UI form fields + save logic |
| `interface/orders/gen_hl7_order.inc.php` | MSH-8 injection + WHTTP `X-API-Key` header |
| `interface/orders/gen_hl7_adt.inc.php` | MSH-8 injection |
| `interface/orders/gen_hl7_siu.inc.php` | MSH-8 injection |
| `interface/orders/gen_hl7_dft.inc.php` | MSH-8 injection |
| `library/hl7_template_engine.inc.php` | `{pp.api_key_name}` and `{pp.api_key_value}` placeholders |

### OIE Channels (3 channels)

| Channel | Port | Listener | Auth Method |
|---------|------|----------|------------|
| CH-E MLLP MDM Documents | 6671 | TCP/MLLP | Preprocessor + Transformer flag pattern |
| FHIR Resource CRUD | 7069 | FHIR Listener | Source Filter (`requestHeaders`) |
| Document Upload | 7059 | HTTP Listener | Source Filter (`headers`) |

### Config Map

| Key | Value | Used By |
|-----|-------|---------|
| `fhir_channel_api_key` | `pmp-fhir-xK9mNqR7sLwJ4hYcB3n` | All channels |

---

## Troubleshooting

### Channel deploys but doesn't appear in statuses
Full nuclear cycle: delete → restart oie_db → restart oie → re-login → import → deploy.

### `'try' without 'catch' or 'finally'` on deploy
Check transformer for `return;` statements or multiple `try/catch` blocks. Use the flag pattern instead.

### Messages rejected even with correct key
1. Check config map value matches exactly (no trailing spaces)
2. For MLLP: Check MSH-8 position — count pipe-delimited fields from MSH (index 7)
3. For HTTP: Check header name case and listener type (FHIR vs HTTP)
4. Use the debug script from the OIE_API_Key_Authentication.md doc

### Deploy returns 500 with StAXSource error
You're sending JSON to the deploy endpoint. Use `Content-Type: application/xml` with `<set><string>...</string></set>`.

### eCW receiving messages with API key visible
MSH-8 stripping code isn't running. Check that the strip code is inside the `if (_apiValid)` block and runs AFTER all processing but BEFORE `} // end if (_apiValid)`.

### Preprocessor passes but transformer rejects (or vice versa)
Both check the same MSH-8 field. If they disagree, the raw string parsing (preprocessor) and XML parsing (transformer) may interpret the field differently. Check for special characters in the key that might be XML-encoded.
