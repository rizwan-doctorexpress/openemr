# Document Upload Failure for Files > 1MB — Nginx `client_max_body_size` Limit

## Summary

Uploading documents larger than ~1MB through the OIE FHIR CRUD channel's `POST /fhir/DocumentReference` endpoint appears to succeed (HTTP 200 returned to the client) but the document is **never stored** in OpenEMR and does not show up in subsequent GET requests.

Root cause: the OpenEMR server's front-facing Nginx reverse proxy rejects the request at the network edge with **HTTP 413 Request Entity Too Large** before it ever reaches OpenEMR's PHP handler. The OIE channel then silently swallows the non-FHIR HTML error page and returns an empty HTTP 200 to the caller.

This is an **infrastructure configuration issue**, not a bug in OIE or OpenEMR application code.

---

## Environments Affected

| Environment | Status |
|---|---|
| Local OIE + Local OpenEMR | ✗ Affected |
| Dev OpenEMR (`dev-openemr.doctorsexpress.ky`) | ✗ Affected |
| UAT OpenEMR | ✗ Affected (same Nginx default) |
| Production OpenEMR | ✗ Expected to be affected unless already tuned |

All environments share the same Nginx `nginx/1.18.0 (Ubuntu)` default configuration.

---

## Reproduction

### Test Setup
- Channel: `DEVSERVER_FHIR_Resource_CRUD.xml`
- Endpoint: `POST http://localhost:7069/fhir/DocumentReference`
- Header: `X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n`
- Payload: FHIR `DocumentReference` resource with base64-encoded PDF

### Test Matrix

| Test File | File Size | Base64 Payload Size | Result Through OIE | Appears in GET |
|---|---|---|---|---|
| `test_SMALL.pdf`   | ~10 KB   | ~14 KB  | HTTP 200 + resource body | ✓ Yes |
| `test_MEDIUM.pdf`  | ~500 KB  | ~667 KB | HTTP 200 + resource body | ✓ Yes |
| `test_LARGE.pdf`   | ~2.5 MB  | ~3.3 MB | HTTP 200 + **empty body** | ✗ No |
| `test_XLARGE.pdf`  | ~5 MB    | ~6.7 MB | HTTP 200 + **empty body** | ✗ No |

### Direct Verification Against OpenEMR

Bypassing OIE and hitting OpenEMR directly with a > 1 MB payload:

```
HTTP/1.1 413 Request Entity Too Large
Server: nginx/1.18.0 (Ubuntu)
Content-Type: text/html

<html>
<head><title>413 Request Entity Too Large</title></head>
<body>
<center><h1>413 Request Entity Too Large</h1></center>
<hr><center>nginx/1.18.0 (Ubuntu)</center>
</body>
</html>
```

The same 413 error is visible in the OpenEMR web UI when attempting to upload a 5 MB file through its native upload form — confirming the limit is **upstream of OpenEMR's PHP layer**.

---

## Root Cause Analysis

### The Data Path

```
Caller
  │
  │ POST /fhir/DocumentReference  (3.3 MB JSON body)
  ▼
OIE Channel (port 7069)
  │ (forwards request)
  ▼
Nginx reverse proxy  ◄── REQUEST REJECTED HERE (HTTP 413)
  │
  ▼
OpenEMR (nginx + PHP-FPM)   ← never receives the request
```

### Why OIE Returns HTTP 200 With Empty Body

The OIE destination connector uses a **FHIR Response Transformer** to parse the response body. When Nginx returns the HTML 413 page:

1. The FHIR parser (HAPI FHIR) attempts to parse the HTML as a FHIR resource.
2. Parser throws `ca.uhn.fhir.parser.DataFormatException: Unknown resource name 'html'`.
3. The exception is caught silently inside the response transformer.
4. The destination's processed response becomes empty.
5. The channel returns the source filter's pre-flight HTTP 200 response with an empty body.

From Mirth event logs:

```
ERROR   destination=OpenEMR FHIR DocumentReference POST
        ca.uhn.fhir.parser.DataFormatException: Unknown resource name 'html'
        (this is probably not a FHIR resource)
```

The caller sees a successful status code and assumes the upload worked — hence the silent data-loss behaviour.

---

## The Fix (Infrastructure)

The OpenEMR server's Nginx and PHP layers must be tuned to accept typical medical-document payload sizes.

### 1. Nginx — Increase `client_max_body_size`

In the OpenEMR server block (or `/etc/nginx/nginx.conf` under the `http {}` block):

```nginx
http {
    # Accept uploads up to 50 MB (covers typical medical docs + base64 overhead)
    client_max_body_size 50M;
    ...
}
```

or per `server {}` block:

```nginx
server {
    server_name dev-openemr.doctorsexpress.ky;
    client_max_body_size 50M;
    ...
}
```

Reload Nginx:

```bash
sudo nginx -t && sudo systemctl reload nginx
```

### 2. PHP — Increase `post_max_size`, `upload_max_filesize`, `memory_limit`

In `/etc/php/<version>/fpm/php.ini` (or OpenEMR's container `php.ini`):

```ini
post_max_size       = 50M
upload_max_filesize = 50M
memory_limit        = 256M
max_execution_time  = 120
max_input_time      = 120
```

Restart PHP-FPM:

```bash
sudo systemctl restart php<version>-fpm
```

### 3. OpenEMR Container (if Dockerized)

If OpenEMR runs in Docker, these values usually need to be set inside the container. Common approaches:

- Mount a custom `php.ini` via `-v custom.ini:/etc/php/conf.d/99-custom.ini`
- Set env vars `PHP_POST_MAX_SIZE=50M`, `PHP_UPLOAD_MAX_FILESIZE=50M` if the image supports them
- Rebuild the Nginx config inside the container with a bumped `client_max_body_size`

### Why 50 MB?

| Raw file size | Base64 overhead (~33%) | FHIR JSON wrapper | Total payload |
|---|---|---|---|
| 10 MB | 13.3 MB | +1 KB | ~13.3 MB |
| 25 MB | 33.3 MB | +1 KB | ~33.3 MB |
| 35 MB | 46.6 MB | +1 KB | ~46.6 MB |

**50 MB** comfortably handles realistic medical document sizes (scanned multi-page PDFs, imaging reports) while providing headroom. Adjust upward only if the deployment actually needs it.

---

## Recommended Application-Layer Follow-Up (OIE Side)

Even after the infrastructure fix, the OIE channel should surface upstream errors instead of silently returning HTTP 200. Suggested hardening (separate task):

1. **Response transformer** — detect non-FHIR responses (content-type `text/html`, or a status code ≥ 400) and pass through the original status code + body to the caller.
2. **Source filter** — optional client-side payload size cap that rejects oversized requests early with a clear `OperationOutcome` before forwarding to OpenEMR.
3. **Logging** — log the actual upstream status code and the first N bytes of any non-JSON response body at WARN level.

This will prevent future data-loss scenarios whenever any upstream error occurs (timeouts, gateway errors, auth failures, etc.).

---

## Verification Plan

After DevOps applies the fix, re-run the test matrix:

```bash
# 10 KB
curl -X POST http://<oie>:7069/fhir/DocumentReference \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n' \
  -d @test_SMALL.json

# 3.3 MB (must now return full resource body, not empty)
curl -X POST http://<oie>:7069/fhir/DocumentReference \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n' \
  -d @test_LARGE.json

# 6.7 MB
curl -X POST http://<oie>:7069/fhir/DocumentReference \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n' \
  -d @test_XLARGE.json
```

Acceptance criteria:

- All four sizes return HTTP 200 **with a populated FHIR `DocumentReference` resource body**.
- Follow-up `GET /fhir/DocumentReference/{id}` returns the uploaded resource.
- `GET /fhir/Binary/{id}` successfully retrieves the original PDF bytes.
- For sizes above the configured limit (>50 MB), caller receives an explicit 413 response (not a silent empty 200).

---

## Files / Artifacts Referenced

- Channel XML: `/Users/apple/Desktop/Archive 4/healthcare_setup/oie/channels/DEVSERVER_FHIR_Resource_CRUD.xml`
- OpenEMR API Key Auth doc: `docker/development-easy/docs/OIE_API_Key_Authentication.md`
- OIE performance doc (related pattern): `docker/development-easy/docs/OIE_OAuth_Token_Caching.md`
