# FHIR Slot Availability API

## Endpoint

```
GET /fhir/Slot?practitioner={uuid}&start={YYYY-MM-DD}&end={YYYY-MM-DD}
```

Returns a weekly (or custom range) calendar view of **all** schedule-hour time slots for a practitioner, with a boolean `booked` field indicating whether each slot has an appointment.

## What the Response Contains

- **All time slots** from `schedule_start` (default 08:00) to `schedule_end` (default 17:00) for every day in the range — matching the OpenEMR calendar GUI grid
- Each slot is 15 minutes (or whatever `$GLOBALS['calendar_interval']` is set to)
- `booked: true` — a patient appointment exists in that slot (Office Visit, Telehealth, etc.)
- `booked: false` — no appointment, the slot is available for booking
- "In Office" and "Out of Office" calendar events are **not** counted as appointments — only real patient appointments mark a slot as booked

## Parameters

| Parameter      | Required | Description                              |
|----------------|----------|------------------------------------------|
| `practitioner` | Yes      | Practitioner UUID from `users.uuid`      |
| `start`        | Yes      | Start date in `YYYY-MM-DD` format        |
| `end`          | Yes      | End date in `YYYY-MM-DD` format          |

### Constraints
- Maximum date range: **31 days**
- `end` must be on or after `start`

## Response Format

```json
{
  "practitioner": {"uuid": "abc-123", "name": "Dr. Smith"},
  "start_date": "2026-04-22",
  "end_date": "2026-04-22",
  "slot_duration_minutes": 15,
  "days": [
    {
      "date": "2026-04-22",
      "day": "Wednesday",
      "slots": [
        {"start": "08:00", "end": "08:15", "booked": false},
        {"start": "08:15", "end": "08:30", "booked": false},
        {"start": "10:00", "end": "10:15", "booked": true},
        {"start": "10:15", "end": "10:30", "booked": true},
        {"start": "14:30", "end": "14:45", "booked": true},
        {"start": "16:45", "end": "17:00", "booked": false}
      ],
      "summary": {"total": 36, "free": 33, "booked": 3}
    }
  ],
  "total_summary": {"total": 36, "free": 33, "booked": 3}
}
```

### Summary Fields
- `total` — total number of time slots in the schedule hours (e.g., 36 for 08:00-17:00 at 15-min intervals)
- `free` — count of slots with `booked: false` (available for new appointments)
- `booked` — count of slots with `booked: true` (already have patient appointments)

## Error Responses

| HTTP Code | Condition                                    |
|-----------|----------------------------------------------|
| 400       | Missing `practitioner` parameter             |
| 400       | Missing `start` or `end` parameter           |
| 400       | Invalid date format (not YYYY-MM-DD)         |
| 400       | `end` before `start`                         |
| 400       | Date range exceeds 31 days                   |
| 404       | Practitioner UUID not found in `users` table |

## How It Works

### Algorithm

1. **Fetch all calendar events** for the date range using `fetchEvents()` from `library/appointments.inc.php` (handles both one-time and recurring events)
2. **For each day**, create a booked-flags array covering all slots in the day (initialized to `false`)
3. **Mark booked slots**: For each event that is a real patient appointment (category ID other than 2=In Office or 3=Out of Office), calculate which 15-min slots it covers and set those to `booked = true`
4. **Build output**: Return all slots from `schedule_start` to `schedule_end` with their booked status

### Configuration

The endpoint respects these OpenEMR globals:
- `$GLOBALS['calendar_interval']` — slot size in minutes (default: 15)
- `$GLOBALS['schedule_start']` — first hour of the schedule (default: 8 = 8:00 AM)
- `$GLOBALS['schedule_end']` — last hour of the schedule (default: 17 = 5:00 PM)

## All Files Modified

### 1. `_rest_routes.inc.php` — New route
Added `GET /fhir/Slot` route in the `$FHIR_ROUTE_MAP` array (after the `GET /fhir/DocumentReference/categories` block). The route handler:
- Validates required parameters (`practitioner`, `start`, `end`)
- Resolves practitioner UUID to `users.id` via SQL
- Fetches all calendar events using `fetchEvents()` from `library/appointments.inc.php`
- Returns all schedule-hour slots with booked/free status and summaries

### 2. `src/Common/Auth/OpenIDConnect/Repositories/ScopeRepository.php` — New OAuth scope
Added `"user/Slot.read"` to the `fhirScopes()` method (alphabetically between `user/Schedule.read` and `user/ServiceRequest.read`). This registers the scope as a valid FHIR scope so OpenEMR accepts it during OAuth token requests.

### 3. `oauth_clients` database table — Registered client update
The registered OAuth client used by the OIE channel must have `user/Slot.read` added to its `scope` column. Run this SQL against the OpenEMR database:

```sql
UPDATE oauth_clients
SET scope = CONCAT(scope, ' user/Slot.read')
WHERE client_id = '<your-client-id>';
```

For the local dev environment (client ID `4wrqfEvclnHrwOf_HlA_E6_EsRdHnmfX70C3_VrFmnA`):
```bash
docker exec development-easy-mysql-1 mariadb -u root -proot openemr -e \
  "UPDATE oauth_clients SET scope = CONCAT(scope, ' user/Slot.read') WHERE client_id = '4wrqfEvclnHrwOf_HlA_E6_EsRdHnmfX70C3_VrFmnA';"
```

### 4. `DEVSERVER_FHIR_Resource_CRUD.xml` — OIE Channel update
Three changes to the Mirth Connect FHIR channel XML:

**a) Resource map** — Added `Slot` as a supported FHIR resource type in the FHIR Listener's `<resourceMap>` with `FHIR_SEARCH_TYPE` interaction:
```xml
<entry>
  <string>Slot</string>
  <com.mirth.connect.connectors.fhir.shared.FhirResourceInfo>
    <enabled>true</enabled>
    <supportedInteractions class="linked-hash-set">
      <com.mirth.connect.connectors.fhir.shared.FhirRestfulInteraction>FHIR_SEARCH_TYPE</com.mirth.connect.connectors.fhir.shared.FhirRestfulInteraction>
    </supportedInteractions>
  </com.mirth.connect.connectors.fhir.shared.FhirResourceInfo>
</entry>
```

**b) OAuth scope** — Added `user/Slot.read` to the scope string in the source transformer's token request.

**c) Postprocessing** — Added `Slot` to the resource name lookup for empty-result messages:
```javascript
else if (destPath.indexOf('/Slot') === 0) resourceName = 'slot';
```

After updating the XML, redeploy the channel using the standard OIE deployment flow:
1. Delete the channel via API
2. Restart `oie_db` container
3. Import the updated channel XML
4. Deploy the channel
5. Restart `oie` container

## Testing

### Direct against local OpenEMR API

```bash
# 1. Get an OAuth token with Slot scope
TOKEN=$(curl -sk -X POST 'https://localhost:9300/oauth2/default/token' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -d 'grant_type=password&client_id=4wrqfEvclnHrwOf_HlA_E6_EsRdHnmfX70C3_VrFmnA&client_secret=4ggwxOIL5nBgqdUXLLOCOkmliw7WjbcxnwrbvEPkoxuksjFfFjkXOmamiFzrJvaO-yyQJh0_7ipSIhWPSYVLqQ&username=admin&password=pass&user_role=users&scope=openid api:fhir user/Slot.read site:default' \
  | python3 -c "import sys,json; print(json.load(sys.stdin)['access_token'])")

# 2. Query slot availability
curl -sk -H "Authorization: Bearer $TOKEN" \
  'https://localhost:9300/apis/default/fhir/Slot?practitioner=<UUID>&start=2026-04-14&end=2026-04-18' | python3 -m json.tool
```

### Via OIE Channel (after channel redeployment)

```bash
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  'http://localhost:7069/fhir/Slot?practitioner=<UUID>&start=2026-04-14&end=2026-04-18' | jq .
```

### Finding a Practitioner UUID

```bash
# Via local API
TOKEN=$(curl -sk -X POST 'https://localhost:9300/oauth2/default/token' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -d 'grant_type=password&client_id=4wrqfEvclnHrwOf_HlA_E6_EsRdHnmfX70C3_VrFmnA&client_secret=4ggwxOIL5nBgqdUXLLOCOkmliw7WjbcxnwrbvEPkoxuksjFfFjkXOmamiFzrJvaO-yyQJh0_7ipSIhWPSYVLqQ&username=admin&password=pass&user_role=users&scope=openid api:fhir user/Practitioner.read site:default' \
  | python3 -c "import sys,json; print(json.load(sys.stdin)['access_token'])")

curl -sk -H "Authorization: Bearer $TOKEN" \
  'https://localhost:9300/apis/default/fhir/Practitioner' | python3 -m json.tool
```

## Verified Test Results

### Test 1: Provider with no appointments
All 36 schedule-hour slots returned as `booked: false`:
```
Summary: {total: 36, free: 36, booked: 0}
08:00 - 08:15 : free
08:15 - 08:30 : free
...
16:45 - 17:00 : free
```

### Test 2: Provider with appointments (Office Visit at 10:00 for 30min, Office Visit at 14:30 for 15min)
```
Summary: {total: 36, free: 33, booked: 3}

08:00 - 08:15 : free
...
09:45 - 10:00 : free
10:00 - 10:15 : BOOKED    <-- 30-min appointment (2 slots)
10:15 - 10:30 : BOOKED
10:30 - 10:45 : free
...
14:15 - 14:30 : free
14:30 - 14:45 : BOOKED    <-- 15-min appointment (1 slot)
14:45 - 15:00 : free
...
16:45 - 17:00 : free
```

### Test 3: Validation errors
| Input | Response |
|-------|----------|
| Missing `practitioner` | `400: {"error": "Missing required parameter: practitioner (UUID)"}` |
| Invalid UUID | `404: {"error": "Practitioner not found for UUID: fake-uuid-000"}` |
| Range > 31 days | `400: {"error": "Date range must not exceed 31 days."}` |
| Missing dates | `400: {"error": "Missing required parameters: start and end (YYYY-MM-DD)"}` |
| Bad date format | `400: {"error": "Invalid date format. Use YYYY-MM-DD."}` |
| `end` before `start` | `400: {"error": "end date must be on or after start date."}` |
