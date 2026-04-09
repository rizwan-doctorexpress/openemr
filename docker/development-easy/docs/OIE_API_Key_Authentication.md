# OIE Channel API Key Authentication

## Overview

OIE (Mirth Connect 4.5.2) channels can be protected with API key authentication using a **JavaScript Source Filter** that validates an `X-API-Key` header against a value stored in the **Configuration Map**. This document covers the implementation details, differences between listener types, and how to apply it to any channel.

---

## Configuration Map Setup

The API key is stored in OIE's global Configuration Map so it can be changed without modifying channel code.

### Setting the Key

1. Open Mirth Connect Administrator (https://localhost:8443)
2. Go to **Settings** > **Configuration Map**
3. Add entry:
   - **Key:** `fhir_channel_api_key`
   - **Value:** `pmp-fhir-xK9mNqR7sLwJ4hYcB3n`
4. Click **Save**

### Accessing in JavaScript

```javascript
var expectedKey = configurationMap.get('fhir_channel_api_key');
// Returns: "pmp-fhir-xK9mNqR7sLwJ4hYcB3n"
```

You can use any key name — `fhir_channel_api_key` is just the convention for FHIR channels.

---

## Header Access: FHIR Listener vs HTTP Listener

This is the most critical difference. Headers are accessed differently depending on the listener type.

### FHIR Listener (e.g., port 7069 CRUD channel)

- Headers are in `sourceMap.get('requestHeaders')`
- Type: `org.apache.commons.collections4.map.CaseInsensitiveMap`
- Values are **Java Lists** (not plain strings)
- Use `.get('header-name')` — returns a `List`, then `.get(0)` for the first value
- **No `.getHeader()` method** — that method does NOT exist on this object
- Case-insensitive key lookup (both `X-API-Key` and `x-api-key` work)

```javascript
var requestHeaders = sourceMap.get('requestHeaders');
var vals = requestHeaders.get('x-api-key');  // Returns java.util.List
var apiKey = '' + vals.get(0);               // First element as string
```

**Available sourceMap keys for FHIR Listener:**
```
fhirInteraction, requestHeaders, requestMethod, remotePort,
requestURI, queryString, fhirType, remoteAddress, destinationSet
```

### HTTP Listener (e.g., port 7059 Upload channel)

- Headers are in `sourceMap.get('headers')`
- Type: `com.mirth.connect.connectors.http.HttpMessageHeaders`
- Values are plain strings
- Use `.getHeader('header-name')` — returns the string directly
- Case-insensitive

```javascript
var headers = sourceMap.get('headers');
var apiKey = '' + headers.getHeader('X-API-Key');  // Returns string directly
```

**Available sourceMap keys for HTTP Listener:**
```
headers, parameters, remoteAddress, remotePort, localAddress,
localPort, method, requestURI, url, queryString, contextPath
```

### Quick Reference

| Feature | FHIR Listener | HTTP Listener |
|---------|--------------|---------------|
| sourceMap key | `requestHeaders` | `headers` |
| Java type | `CaseInsensitiveMap` | `HttpMessageHeaders` |
| Access method | `.get('key')` returns List | `.getHeader('key')` returns String |
| Extract value | `.get('key').get(0)` | `.getHeader('key')` |
| Case sensitive | No | No |

---

## Source Filter Implementation

### For FHIR Listener Channels

Add a **JavaScript Rule** to the channel's **Source Filter**:

```javascript
// API Key Authentication — validate X-API-Key header against Configuration Map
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
    var ip = sourceMap.get('remoteAddress') || 'unknown';
    logger.warn('[CHANNEL-NAME] Rejected request - invalid or missing API key from ' + ip);
    var oo = JSON.stringify({
        resourceType: 'OperationOutcome',
        issue: [{
            severity: 'error',
            code: 'security',
            diagnostics: 'Invalid or missing API key'
        }]
    });
    responseMap.put('d1', ResponseFactory.getErrorResponse(oo, true, 'application/fhir+json'));
    return false;
}
```

### For HTTP Listener Channels

```javascript
// API Key Authentication — validate X-API-Key header against Configuration Map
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
    var ip = sourceMap.get('remoteAddress') || 'unknown';
    logger.warn('[CHANNEL-NAME] Rejected request - invalid or missing API key from ' + ip);
    responseMap.put('d1', ResponseFactory.getErrorResponse(
        '{"error":"Invalid or missing API key"}', true, 'application/json'
    ));
    return false;
}
```

---

## XML Structure for Source Filter

When adding the filter to a channel XML file, it goes inside `<sourceConnector>` > `<filter>`. The JavaScript `&&` must be XML-escaped as `&amp;&amp;`.

```xml
<filter version="4.5.2">
  <elements>
    <com.mirth.connect.plugins.javascriptrule.JavaScriptRule version="4.5.2">
      <name>API Key Authentication</name>
      <sequenceNumber>0</sequenceNumber>
      <enabled>true</enabled>
      <script>
// API Key Authentication
var expectedKey = configurationMap.get('fhir_channel_api_key');
var requestHeaders = sourceMap.get('requestHeaders');
var apiKey = '';
if (requestHeaders != null) {
    var vals = requestHeaders.get('x-api-key');
    if (vals != null &amp;&amp; vals.size() > 0) {
        apiKey = '' + vals.get(0);
    }
}
if (apiKey !== '' &amp;&amp; apiKey === ('' + expectedKey)) {
    return true;
} else {
    var ip = sourceMap.get('remoteAddress') || 'unknown';
    logger.warn('[FHIR-CRUD] Rejected request - invalid or missing API key from ' + ip);
    var oo = JSON.stringify({resourceType:'OperationOutcome',issue:[{severity:'error',code:'security',diagnostics:'Invalid or missing API key'}]});
    responseMap.put('d1', ResponseFactory.getErrorResponse(oo, true, 'application/fhir+json'));
    return false;
}
      </script>
    </com.mirth.connect.plugins.javascriptrule.JavaScriptRule>
  </elements>
</filter>
```

**Important XML notes:**
- `&&` must be written as `&amp;&amp;` in XML
- `<` must be written as `&lt;` if used in comparisons (but `>` is fine as-is)
- The `<script>` content is NOT wrapped in CDATA — use XML entities for special characters
- The filter element goes between `</transformer>` and `<transportName>` in the sourceConnector

### Placement in Channel XML

```xml
<sourceConnector version="4.5.2">
  <metaDataId>0</metaDataId>
  <name>...</name>
  <properties>...</properties>
  <transformer>...</transformer>

  <!-- FILTER GOES HERE -->
  <filter version="4.5.2">
    <elements>
      <com.mirth.connect.plugins.javascriptrule.JavaScriptRule>
        ...
      </com.mirth.connect.plugins.javascriptrule.JavaScriptRule>
    </elements>
  </filter>

  <transportName>FHIR Listener</transportName>
  <mode>SOURCE</mode>
  <enabled>true</enabled>
</sourceConnector>
```

If the channel XML already has an empty `<filter>` tag like `<filter version="4.5.2"/>`, replace it with the full block above.

---

## How to Apply to a New Channel

### Step-by-step:

1. **Identify the listener type** — check `<transportName>` in the XML:
   - `FHIR Listener` → use `sourceMap.get('requestHeaders')` with `.get().get(0)`
   - `HTTP Listener` → use `sourceMap.get('headers')` with `.getHeader()`

2. **Add the Configuration Map key** (if not already set):
   - Key: `fhir_channel_api_key`
   - Value: your API key string

3. **Add the Source Filter** to the channel XML (see XML structure above)

4. **Escape special characters** in the JavaScript for XML (`&&` → `&amp;&amp;`)

5. **Deploy the channel** using the standard flow:
   - Delete existing channel
   - Import updated XML
   - Deploy
   - Restart OIE

6. **Test three cases:**
   - With valid `X-API-Key` header → should return data
   - Without header → should be rejected (empty response)
   - With wrong key → should be rejected (empty response)

### Sending the API Key

**curl:**
```bash
curl -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" http://localhost:7069/fhir/Patient
```

**Postman:**
- Go to the request or collection **Headers** tab
- Add header: `X-API-Key` = `pmp-fhir-xK9mNqR7sLwJ4hYcB3n`

**Echelon/programmatic:**
- Add `X-API-Key` header to every HTTP request to the OIE channel

---

## Debugging Header Access

If the filter rejects all requests (even with correct key), use this debug script to discover how headers are exposed:

```javascript
// Temporary debug filter — log all sourceMap keys and header access methods
var smKeys = [];
var smIter = sourceMap.keySet().iterator();
while (smIter.hasNext()) { smKeys.push('' + smIter.next()); }
logger.info('[DEBUG] sourceMap keys: ' + smKeys.join(', '));

// Try both header access patterns
var rh = sourceMap.get('requestHeaders');  // FHIR Listener
var hh = sourceMap.get('headers');         // HTTP Listener

if (rh != null) {
    logger.info('[DEBUG] requestHeaders type: ' + rh.getClass().getName());
    try { logger.info('[DEBUG] get(x-api-key): ' + rh.get('x-api-key')); } catch(e) { logger.info('[DEBUG] get failed: ' + e); }
}
if (hh != null) {
    logger.info('[DEBUG] headers type: ' + hh.getClass().getName());
    try { logger.info('[DEBUG] getHeader(X-API-Key): ' + hh.getHeader('X-API-Key')); } catch(e) { logger.info('[DEBUG] getHeader failed: ' + e); }
}

return true;  // Allow all while debugging
```

Deploy with `return true`, send a test request with the header, then check logs:
```bash
docker logs oie 2>&1 | grep DEBUG | tail -10
```

---

## Currently Protected Channels

| Channel | Port | Listener Type | Config Map Key | Status |
|---------|------|--------------|----------------|--------|
| DEVSERVER_FHIR_Resource_CRUD | 7069 | FHIR Listener | `fhir_channel_api_key` | Active |
| DEVSERVER_Document_Upload | 7059 | HTTP Listener | — | Not yet protected |

---

## Response on Rejection

When a request is rejected by the filter:
- `return false` prevents the message from reaching any destination
- `responseMap.put('d1', ...)` sends an error response back to the caller
- The response body contains a FHIR OperationOutcome (for FHIR channels) or plain JSON error (for HTTP channels)
- The rejection is logged with the remote IP address at WARN level

**Note:** In some cases the rejected response may appear as an empty body to the caller depending on OIE's response handling. The key behavior is that the request does NOT reach OpenEMR.
