# FHIR Slot Availability API

## Endpoint

```
GET /fhir/Slot?practitioner={uuid}&start={YYYY-MM-DD}&end={YYYY-MM-DD}
```

Returns a FHIR **Bundle** (searchset) of **Slot** resources representing all schedule-hour time slots for a practitioner, with `status` of `"free"` or `"busy"`.

## What the Response Contains

- A FHIR `Bundle` with `type: "searchset"` containing individual `Slot` resources
- **All time slots** from `schedule_start` (default 08:00) to `schedule_end` (default 17:00) for every day in the range
- Each Slot resource has:
  - `status: "busy"` — a patient appointment exists in that slot
  - `status: "free"` — no appointment, the slot is available for booking
  - `start` / `end` — ISO 8601 datetime instants (e.g., `2026-04-22T08:00:00`)
  - `schedule.reference` — reference to the practitioner's Schedule (`Schedule/{uuid}`)
- Summary counts (total/free/busy) are carried as an extension on the Bundle
- "In Office" and "Out of Office" calendar events are **not** counted as appointments
- Errors return FHIR `OperationOutcome`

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
  "resourceType": "Bundle",
  "type": "searchset",
  "total": 36,
  "extension": [
    {
      "url": "http://openemr.org/fhir/StructureDefinition/slot-summary",
      "extension": [
        {"url": "totalSlots", "valueInteger": 36},
        {"url": "freeSlots", "valueInteger": 33},
        {"url": "busySlots", "valueInteger": 3},
        {"url": "slotDurationMinutes", "valueInteger": 15},
        {"url": "practitionerName", "valueString": "Dr. Smith"},
        {"url": "practitionerUuid", "valueString": "abc-123-def-456"}
      ]
    }
  ],
  "entry": [
    {
      "resource": {
        "resourceType": "Slot",
        "id": "abc-123-def-456-2026-04-22-0",
        "status": "free",
        "start": "2026-04-22T08:00:00",
        "end": "2026-04-22T08:15:00",
        "schedule": {
          "reference": "Schedule/abc-123-def-456",
          "display": "Dr. Smith"
        }
      }
    },
    {
      "resource": {
        "resourceType": "Slot",
        "id": "abc-123-def-456-2026-04-22-8",
        "status": "busy",
        "start": "2026-04-22T10:00:00",
        "end": "2026-04-22T10:15:00",
        "schedule": {
          "reference": "Schedule/abc-123-def-456",
          "display": "Dr. Smith"
        }
      }
    }
  ]
}
```

### FHIR Slot Resource Fields

| Field | Description |
|-------|-------------|
| `resourceType` | Always `"Slot"` |
| `id` | Unique identifier: `{practitioner-uuid}-{date}-{index}` |
| `status` | `"free"` (available) or `"busy"` (has appointment) |
| `start` | ISO 8601 datetime (e.g., `2026-04-22T08:00:00`) |
| `end` | ISO 8601 datetime (e.g., `2026-04-22T08:15:00`) |
| `schedule.reference` | `Schedule/{practitioner-uuid}` |
| `schedule.display` | Practitioner display name |

### Bundle Summary Extension

The Bundle carries a complex extension at `http://openemr.org/fhir/StructureDefinition/slot-summary` with:

| Sub-extension | Type | Description |
|---------------|------|-------------|
| `totalSlots` | `valueInteger` | Total schedule-hour slots in the range |
| `freeSlots` | `valueInteger` | Count of slots with `status: "free"` |
| `busySlots` | `valueInteger` | Count of slots with `status: "busy"` |
| `slotDurationMinutes` | `valueInteger` | Slot duration (from `calendar_interval`) |
| `practitionerName` | `valueString` | Practitioner display name |
| `practitionerUuid` | `valueString` | Practitioner UUID |

## Error Responses

All errors return a FHIR `OperationOutcome`:

```json
{
  "resourceType": "OperationOutcome",
  "issue": [
    {
      "severity": "error",
      "code": "required",
      "diagnostics": "Missing required parameter: practitioner (UUID)"
    }
  ]
}
```

| HTTP Code | FHIR Issue Code | Condition |
|-----------|-----------------|-----------|
| 400 | `required` | Missing `practitioner` parameter |
| 400 | `required` | Missing `start` or `end` parameter |
| 400 | `invalid` | Invalid date format (not YYYY-MM-DD) |
| 400 | `invalid` | `end` before `start` |
| 400 | `business-rule` | Date range exceeds 31 days |
| 404 | `not-found` | Practitioner UUID not found in `users` table |

## How It Works

### Algorithm

1. **Fetch all calendar events** for the date range using `fetchEvents()` from `library/appointments.inc.php` (handles both one-time and recurring events)
2. **For each day**, create a booked-flags array covering all slots in the day (initialized to `false`)
3. **Mark booked slots**: For each event that is a real patient appointment (category ID other than 2=In Office or 3=Out of Office), calculate which slots it covers and set those to `busy`
4. **Build FHIR Slot resources**: Return each slot as a FHIR Slot resource with `status`, `start`, `end`, `schedule`
5. **Wrap in Bundle**: Return all Slot resources in a FHIR Bundle (searchset) with summary extension

### Configuration

The endpoint respects these OpenEMR globals:
- `$GLOBALS['calendar_interval']` — slot size in minutes (default: 15)
- `$GLOBALS['schedule_start']` — first hour of the schedule (default: 8 = 8:00 AM)
- `$GLOBALS['schedule_end']` — last hour of the schedule (default: 17 = 5:00 PM)

## All Files Modified

### 1. `_rest_routes.inc.php` — Route handler
`GET /fhir/Slot` route in the `$FHIR_ROUTE_MAP` array. Returns a FHIR Bundle of Slot resources with OperationOutcome for errors.

### 2. `src/Common/Auth/OpenIDConnect/Repositories/ScopeRepository.php` — OAuth scope
Added `"user/Slot.read"` to the `fhirScopes()` method.

### 3. `oauth_clients` database table — Registered client update
The registered OAuth client must have `user/Slot.read` in its `scope` column:

```sql
UPDATE oauth_clients
SET scope = CONCAT(scope, ' user/Slot.read')
WHERE client_id = '<your-client-id>';
```

### 4. `DEVSERVER_FHIR_Resource_CRUD.xml` — OIE Channel
- Added `Slot` resource type with `FHIR_SEARCH_TYPE` interaction
- Added `user/Slot.read` to OAuth scope in token request
- Added `Slot` to postprocessing resource name lookup

## Testing

### Via OIE Channel

```bash
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  'http://localhost:7069/fhir/Slot?practitioner=<UUID>&start=2026-04-14&end=2026-04-14' | python3 -m json.tool
```

### Direct against local OpenEMR API

```bash
TOKEN=$(curl -sk -X POST 'https://localhost:9300/oauth2/default/token' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -d 'grant_type=password&client_id=<CLIENT_ID>&client_secret=<CLIENT_SECRET>&username=admin&password=pass&user_role=users&scope=openid api:fhir user/Slot.read site:default' \
  | python3 -c "import sys,json; print(json.load(sys.stdin)['access_token'])")

curl -sk -H "Authorization: Bearer $TOKEN" \
  'https://localhost:9300/apis/default/fhir/Slot?practitioner=<UUID>&start=2026-04-14&end=2026-04-14' | python3 -m json.tool
```

### Error testing

```bash
# Missing practitioner → 400 OperationOutcome
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  'http://localhost:7069/fhir/Slot?start=2026-04-14&end=2026-04-14'

# Invalid UUID → 404 OperationOutcome
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  'http://localhost:7069/fhir/Slot?practitioner=fake-uuid&start=2026-04-14&end=2026-04-14'

# Range > 31 days → 400 OperationOutcome
curl -s -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  'http://localhost:7069/fhir/Slot?practitioner=<UUID>&start=2026-01-01&end=2026-12-31'
```
