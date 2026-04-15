# OIE OAuth Token Caching

Performance optimization that caches the OpenEMR OAuth `access_token` inside the OIE channel so we don't pay the ~2.5 second token-fetch cost on every incoming request.

## Problem

Before this change, every request entering the `DEVSERVER_FHIR_Resource_CRUD` channel triggered a full OAuth `password` grant exchange against OpenEMR:

```
Postman → OIE → POST /oauth2/default/token  (≈ 2.5s)
              → GET  /apis/.../fhir/...     (≈ 1.1s)
              ← response                     ≈ 4.4s total
```

OpenEMR access tokens are valid for **3600 seconds (1 hour)** by default, but the channel was discarding each token after a single use.

### Measured baseline (before fix)

| Endpoint | Total time |
|---|---|
| `/oauth2/default/token` (direct) | ~2.5s |
| `/DocumentReference/categories?id=4` (direct) | ~1.1s |
| `/DocumentReference/categories?id=4` (via OIE) | **~4.4s** |

## Solution

Cache the access token in `globalChannelMap` and reuse it until expiry.

### Mirth storage scopes used

| Scope | Lifetime | Why we picked it |
|---|---|---|
| `channelMap` | one message | ❌ too short |
| `globalChannelMap` | until channel is undeployed | ✅ shared across messages, scoped to one channel |
| `globalMap` | until OIE restarts | ❌ leaks token across all channels |

`globalChannelMap` is the right choice: it's thread-safe, survives across messages, and is automatically cleared when the channel is redeployed.

### Implementation

In the source transformer of `DEVSERVER_FHIR_Resource_CRUD`, the token-fetch block is now wrapped with a cache check:

```javascript
// ---- TOKEN CACHE CHECK ----
var cachedToken   = globalChannelMap.get('cachedToken');
var cachedExpires = globalChannelMap.get('cachedTokenExpires');
var nowMs         = new Date().getTime();
var SAFETY_MS     = 60000; // refresh 60s before actual expiry

if (cachedToken != null && cachedExpires != null
    && nowMs < (Number(cachedExpires) - SAFETY_MS)) {
    // Cache hit - reuse
    var remainingSec = Math.floor((Number(cachedExpires) - nowMs) / 1000);
    logger.info('[DEVSRV-FHIR][3] CACHE HIT - reusing token (expires in ' + remainingSec + 's)');
    channelMap.put('authHeader', 'Bearer ' + cachedToken);
} else {
    // Cache miss - fetch new token
    logger.info('[DEVSRV-FHIR][3] CACHE MISS - requesting new token from: ' + tokenUrl);

    /* ... existing HTTP POST to /oauth2/default/token ... */

    if (statusCode === 200) {
        var jsonResponse = JSON.parse(responseBody);
        var accessToken  = jsonResponse.access_token;
        var expiresInSec = jsonResponse.expires_in ? Number(jsonResponse.expires_in) : 3600;
        var expiresAtMs  = nowMs + (expiresInSec * 1000);

        // Store in cache
        globalChannelMap.put('cachedToken', accessToken);
        globalChannelMap.put('cachedTokenExpires', expiresAtMs);

        channelMap.put('authHeader', 'Bearer ' + accessToken);
        logger.info('[DEVSRV-FHIR][5] Token OK and CACHED (length: '
                    + accessToken.length + ', valid for ' + expiresInSec + 's)');
    }
}
```

### Key design decisions

- **Trust `expires_in` from OpenEMR.** Don't hardcode a TTL — if an admin extends the token lifetime in OpenEMR Globals, the cache automatically respects the new value.
- **60-second safety margin.** Refresh slightly before actual expiry to avoid sending a token that expires mid-flight to OpenEMR.
- **Fallback expiry of 3600s** if `expires_in` is missing from the response.

## Results

Measured on local OIE after deploying the cached version (5 sequential requests):

| Request | Total time | Cache state |
|---|---|---|
| #1 (cold) | **4.55s** | MISS → fetched token |
| #2 | **0.71s** | HIT |
| #3 | **0.70s** | HIT |
| #4 | **0.80s** | HIT |
| #5 | **0.78s** | HIT |

**~84% latency reduction** (~6.3x speedup) for cached requests.

### Log evidence

```
[DEVSRV-FHIR][3] CACHE MISS - requesting new token from: https://dev-openemr.../token
[DEVSRV-FHIR][5] Token OK and CACHED (length: 1154, valid for 3600s)
[DEVSRV-FHIR][3] CACHE HIT - reusing token (expires in 3594s)
[DEVSRV-FHIR][3] CACHE HIT - reusing token (expires in 3592s)
[DEVSRV-FHIR][3] CACHE HIT - reusing token (expires in 3591s)
```

## Behavior over time

- **Channel deploy / redeploy / OIE restart** → cache cleared → next request pays the ~3s token cost (one-time)
- **During the 1-hour token lifetime** → every request is sub-second
- **Just before expiry (within 60s)** → next request triggers a refresh
- **After expiry** → exactly one slow request, then fast again for another hour

## Token lifetime configuration

The cache lifetime is dictated by OpenEMR's `expires_in` value in the OAuth token response. To change it:

1. Log in to OpenEMR Admin → **Globals** → **Connectors** tab
2. Set **OAuth2 Access Token Duration** (in seconds)
   - Default: `3600` (1 hour)
   - Reasonable production values: `3600` to `14400` (1 to 4 hours)
   - Longer lifetimes = fewer slow refreshes but slightly higher security exposure if a token is leaked
3. Save — the OIE cache will pick up the new value automatically on the next refresh

## Thread safety

`globalChannelMap.get()` and `globalChannelMap.put()` are thread-safe in Mirth. Concurrent requests that both miss the cache simultaneously will each fetch a token (worst case: two redundant token fetches at startup), but the cache stays consistent — no corruption is possible.

## Failure modes & recovery

| Scenario | Behavior |
|---|---|
| OpenEMR token endpoint down | Cache miss → token fetch fails → `authHeader` empty → request to OpenEMR returns 401 |
| Token revoked mid-cache (rare) | Next OpenEMR call returns 401. Cache is **not** cleared automatically — would be cleared on channel redeploy or after expiry |
| OIE restart | Cache empty → first request after restart pays the cold cost once |
| Channel undeploy | Cache cleared automatically by Mirth |

### Optional hardening (not currently implemented)

- **401-retry loop**: on 401 from OpenEMR, clear the cache and retry once with a fresh token. Useful if tokens are revoked mid-cache. Adds ~10 lines of JS.

## Where to apply this pattern

Currently implemented in:
- ✅ `DEVSERVER_FHIR_Resource_CRUD.xml` (port 7069 `/fhir`)

Should also be applied to (same OAuth pattern):
- ⏳ `ECW_FHIR_Patient_Channel.xml` — talks to eClinicalWorks via SMART backend services JWT (different auth flow, but same caching principle applies)
- ⏳ Any future channel that calls `/oauth2/default/token` per request

## Files changed

- `oie/channels/DEVSERVER_FHIR_Resource_CRUD.xml` — wrapped token-fetch block with cache check, added `globalChannelMap` reads/writes

## Deployment

Standard OIE deploy flow:

1. Delete the existing channel via API
2. Restart `oie_db` container
3. Re-login (cookies invalidated)
4. Import the updated XML
5. Deploy the channel
6. Test — first request slow (cold), subsequent requests fast

## References

- Mirth Connect 4.5.2 docs — `globalChannelMap` scope
- OpenEMR OAuth2 Server — `oauth2/default/token` endpoint, `expires_in` field
