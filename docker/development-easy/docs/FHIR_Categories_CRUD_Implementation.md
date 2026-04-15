# Document Categories CRUD API

## Overview

Full CRUD support for managing OpenEMR document categories (folders) via the FHIR API route.

- **GET** endpoints return **plain JSON** (Echelon-mapped format) with fields like `id`, `name`, `has_children`, `codes`, `children`, `files`.
- **POST/PUT/DELETE** endpoints use **FHIR format** — categories are represented as FHIR **List** resources (`resourceType: "List"`), errors and delete confirmations as **OperationOutcome**.

Categories use a Modified Preorder Tree Traversal (MPTT) hierarchy managed by the `CategoryTree` class.

## FHIR Resource Mapping (POST/PUT only)

| OpenEMR Field | FHIR List Field |
|---------------|-----------------|
| `name` | `title` |
| `id` | `id` |
| `codes` | `code.coding[].system` + `code.coding[].code` |
| `parent` | `extension[category-parent-id].valueInteger` |
| `aco_spec` | `extension[category-aco-spec].valueString` |
| `value` | `extension[category-value].valueString` |

### Code System Mapping

| OpenEMR Prefix | FHIR System URI |
|----------------|-----------------|
| `LOINC` | `http://loinc.org` |
| `SNOMED` | `http://snomed.info/sct` |
| `ICD10` | `http://hl7.org/fhir/sid/icd-10-cm` |
| `CPT4` | `http://www.ama-assn.org/go/cpt` |

## Endpoints

| Method | Route | Response Format |
|--------|-------|-----------------|
| GET | `/fhir/DocumentReference/categories` | Plain JSON `{categories: [...], total: N}` |
| GET | `/fhir/DocumentReference/categories?id=6` | Plain JSON `{id, name, children, files}` |
| POST | `/fhir/DocumentReference/categories` | FHIR `List` (created resource) — 201 |
| PUT | `/fhir/DocumentReference/categories` | FHIR `List` (updated resource) — 200 |
| DELETE | `/fhir/DocumentReference/categories?id=15` | FHIR `OperationOutcome` — 200 |
| *errors* | *any* | FHIR `OperationOutcome` |

## Request/Response Examples

### GET — All Categories (plain JSON)

```
GET /fhir/DocumentReference/categories
```

**Response (200):**
```json
{
  "categories": [
    {
      "id": 43,
      "name": "Accident Forms",
      "has_children": false,
      "codes": "AF"
    },
    {
      "id": 6,
      "name": "Advance Directive",
      "has_children": true,
      "codes": "LOINC:LP173418-7"
    }
  ],
  "total": 39
}
```

### GET — Single Category (plain JSON with children and files)

```
GET /fhir/DocumentReference/categories?id=14
```

**Response (200):**
```json
{
  "id": 14,
  "name": "Eye Module",
  "children": [
    {
      "id": 15,
      "name": "Communication - Eye",
      "has_children": false
    },
    {
      "id": 21,
      "name": "AntSeg Photos - Eye",
      "has_children": false
    }
  ],
  "files": []
}
```

### POST — Create Category

**Request:** Send a FHIR `List` resource:
```json
{
  "resourceType": "List",
  "title": "Radiology Reports",
  "code": {
    "coding": [{"system": "http://loinc.org", "code": "LP29684-5"}]
  },
  "extension": [
    {
      "url": "http://openemr.org/fhir/StructureDefinition/category-parent-id",
      "valueInteger": 1
    },
    {
      "url": "http://openemr.org/fhir/StructureDefinition/category-aco-spec",
      "valueString": "patients|docs"
    }
  ]
}
```

- `title` (required): Category name, must be unique among siblings
- Extension `category-parent-id` (required): Parent category ID (1 = root)
- Extension `category-aco-spec` (optional): ACL spec, defaults to `"patients|docs"`
- Extension `category-value` (optional): Category value
- `code.coding` (optional): Medical code with system URI

**Response (201):** The created `List` resource (same structure as GET single).

### PUT — Update Category

**Request:** Send a FHIR `List` resource with `id`:
```json
{
  "resourceType": "List",
  "id": "15",
  "title": "Radiology & Imaging",
  "code": {
    "coding": [{"system": "http://loinc.org", "code": "LP29684-5"}]
  },
  "extension": [
    {
      "url": "http://openemr.org/fhir/StructureDefinition/category-aco-spec",
      "valueString": "patients|docs"
    }
  ]
}
```

- `id` (required): Category ID to update (cannot be 1/root)
- `title` (required): New name, must be unique among siblings

**Response (200):** The updated `List` resource.

### DELETE — Delete Category

```
DELETE /fhir/DocumentReference/categories?id=15
```

**Response (200):**
```json
{
  "resourceType": "OperationOutcome",
  "issue": [
    {
      "severity": "information",
      "code": "informational",
      "diagnostics": "Category 'Radiology Reports' deleted successfully. 3 document(s) reassigned to parent category."
    }
  ]
}
```

**Behavior:**
- Documents in the deleted category are reassigned to the parent category
- Child categories are promoted to the deleted category's parent (MPTT promotion)
- The root category (id=1) cannot be deleted

## Error Responses

All errors return a FHIR `OperationOutcome`:

```json
{
  "resourceType": "OperationOutcome",
  "issue": [
    {
      "severity": "error",
      "code": "not-found",
      "diagnostics": "Category not found"
    }
  ]
}
```

| HTTP Code | FHIR Issue Code | Condition |
|-----------|-----------------|-----------|
| 400 | `required` / `invalid` | Missing or invalid required fields |
| 403 | `business-rule` | Attempting to modify/delete root category (id=1) |
| 404 | `not-found` | Category or parent not found |
| 409 | `duplicate` | Duplicate category name under same parent |

## Verification Commands

### Direct OpenEMR API (port 9300)

```bash
# Get OAuth token first, then:

# List all (Bundle)
curl -k -H "Authorization: Bearer {token}" \
  https://localhost:9300/apis/default/fhir/DocumentReference/categories

# Get single (List)
curl -k -H "Authorization: Bearer {token}" \
  'https://localhost:9300/apis/default/fhir/DocumentReference/categories?id=1'

# Create (List)
curl -k -X POST \
  -H "Authorization: Bearer {token}" \
  -H "Content-Type: application/json" \
  -d '{"resourceType":"List","title":"Test Category","extension":[{"url":"http://openemr.org/fhir/StructureDefinition/category-parent-id","valueInteger":1}]}' \
  https://localhost:9300/apis/default/fhir/DocumentReference/categories

# Update (List)
curl -k -X PUT \
  -H "Authorization: Bearer {token}" \
  -H "Content-Type: application/json" \
  -d '{"resourceType":"List","id":"15","title":"Renamed Category"}' \
  https://localhost:9300/apis/default/fhir/DocumentReference/categories

# Delete (OperationOutcome)
curl -k -X DELETE \
  -H "Authorization: Bearer {token}" \
  'https://localhost:9300/apis/default/fhir/DocumentReference/categories?id=15'
```

### Via OIE (port 7069)

```bash
# Create
curl -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  -X POST -H "Content-Type: application/json" \
  -d '{"resourceType":"List","title":"Test","extension":[{"url":"http://openemr.org/fhir/StructureDefinition/category-parent-id","valueInteger":1}]}' \
  http://localhost:7069/fhir/DocumentReference/categories

# Update
curl -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  -X PUT -H "Content-Type: application/json" \
  -d '{"resourceType":"List","id":"15","title":"Renamed"}' \
  http://localhost:7069/fhir/DocumentReference/categories

# Delete
curl -H "X-API-Key: pmp-fhir-xK9mNqR7sLwJ4hYcB3n" \
  -X DELETE \
  'http://localhost:7069/fhir/DocumentReference/categories?id=15'
```

## Implementation Details

- **File modified:** `_rest_routes.inc.php` — four routes in `$FHIR_ROUTE_MAP` (GET updated + POST/PUT/DELETE added)
- **FHIR resource type:** `List` (curated collection) with OpenEMR extensions
- **Classes used:** `CategoryTree` (extends `Tree`) from `library/classes/`
- **MPTT integrity:** All operations use `CategoryTree` methods which maintain MPTT left/right boundaries
- **Pre-validation:** Routes check for duplicate names before calling `Tree::add_node()`/`edit_node()` to avoid `die()` calls in the legacy class
- **ACL:** All mutation routes use `RestConfig::authorization_check("patients", "docs")`
