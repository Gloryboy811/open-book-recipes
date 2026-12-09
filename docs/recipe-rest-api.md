# Recipe REST API

Open Book Recipes exposes an authenticated endpoint for creating recipes through the same persistence service used by the WordPress admin editor.

## Endpoint

`POST /wp-json/open-book-recipes/v1/recipes`

The endpoint requires an authenticated WordPress user with the capability WordPress assigns to creating `recipes`. Use HTTPS and a WordPress Application Password for server-to-server clients, or the normal WordPress REST cookie + nonce flow for browser clients.

New recipes are drafts by default. The caller must explicitly request `pending` or `publish`. Publishing additionally requires the recipe post type's publish capability. The endpoint does not accept arbitrary post types or statuses.

## Request body

Send JSON with the following shape:

```json
{
  "title": "Creamy lemon chicken",
  "content": "An optional introduction.",
  "excerpt": "A short archive description.",
  "status": "draft",
  "recipe": {
    "components": [
      {
        "title": "Main",
        "ingredients": [
          {
            "title": "Chicken thighs",
            "amount": "600",
            "denom": "g",
            "extra": "Boneless and skinless"
          },
          {
            "title": "Olive oil",
            "amount": "1",
            "denom": "tbsp",
            "extra": ""
          }
        ]
      }
    ],
    "steps": [
      "Season the chicken.",
      "Brown the chicken in a hot pan."
    ],
    "notes": "Optional recipe notes.",
    "times": {
      "prepHrs": 0,
      "prepMins": 15,
      "cookHrs": 0,
      "cookMins": 25,
      "totalHrs": 0,
      "totalMins": 40
    },
    "details": {
      "cals": 520,
      "serves": 4,
      "url": "",
      "difficulty": "Easy"
    },
    "nutrition_titles": ["Protein", "Carbohydrates"],
    "nutrition_amounts": ["42 g", "12 g"],
    "featured_media": 123,
    "gallery_ids": [124, 125],
    "taxonomies": {
      "mealtime": ["dinner"],
      "cuisine": ["italian"]
    }
  }
}
```

### Field reference

| Field | Type | Notes |
| --- | --- | --- |
| `title` | string, required | Recipe post title. |
| `content` | string | Optional WordPress post content/introduction. |
| `excerpt` | string | Optional archive excerpt. |
| `status` | string | `draft` (default), `pending`, or `publish`. |
| `recipe.components` | array | Component groups. Each has a `title` and an `ingredients` array. |
| `recipe.components[].ingredients[]` | array | Each ingredient uses `title`, `amount`, `denom`, and `extra` strings. |
| `recipe.steps` | string array | One direction per item, in display order. |
| `recipe.notes` | string | Optional notes. |
| `recipe.times` | object | `prepHrs`, `prepMins`, `cookHrs`, `cookMins`, `totalHrs`, `totalMins`. |
| `recipe.details` | object | `cals`, `serves`, `url`, and `difficulty`. |
| `recipe.nutrition_titles` | string array | Nutrition labels. |
| `recipe.nutrition_amounts` | string array | Nutrition values, in matching order. |
| `recipe.featured_media` | integer | Existing image attachment ID. |
| `recipe.gallery_ids` | integer array | Existing image attachment IDs. |
| `recipe.taxonomies` | object | Optional `mealtime` and `cuisine` arrays. Values may be existing term IDs or slugs. |

The recipe metadata fields are optional; omitted collections are stored as empty collections for a newly created recipe. Taxonomy values must refer to existing terms. The API does not create terms implicitly. Referenced media must be image attachments the authenticated user is allowed to edit/use.

The endpoint writes the plugin's existing metadata schema via `RecipeBook_Recipe_Service`; it does not simulate admin form submissions or create a parallel storage format.

## Authentication example

Create an Application Password for a WordPress user with recipe creation permissions, then send it over HTTPS:

```bash
curl --request POST \
  --user 'api-user:xxxx xxxx xxxx xxxx xxxx xxxx' \
  --header 'Content-Type: application/json' \
  --data @recipe.json \
  'https://example.com/wp-json/open-book-recipes/v1/recipes'
```

For a publish request, the user must also have the relevant publish capability. If the caller references featured or gallery images, the user must be allowed to edit those attachments.

## Idempotency

Clients may send an `Idempotency-Key` header (up to 200 characters). A repeat request from the same user with the same key returns the previously created recipe for up to 24 hours, rather than creating another one. This is a best-effort retry safeguard backed by the WordPress transient API; it is not a distributed lock for simultaneous duplicate requests.

## Responses

- `201 Created`: recipe created.
- `200 OK`: previously created recipe returned for a repeated idempotency key.
- `400 Bad Request`: invalid payload, unsupported status, unknown taxonomy term, or invalid media reference.
- `401 Unauthorized`: no authenticated WordPress user.
- `403 Forbidden`: user lacks recipe creation, publish, taxonomy assignment, or media permissions.

A successful response contains the new recipe's `id`, `title`, `status`, public `link`, `featured_media` ID, and `gallery_ids`.

## Scope

This initial API supports recipe creation only. Updating recipes, uploading media, and MCP transport are deliberately separate follow-up work. An MCP server should call this API rather than writing WordPress posts or metadata directly.


## Reading recipes

The authenticated read endpoints are:

- `GET /wp-json/open-book-recipes/v1/recipes`: paginated recipe summaries.
- `GET /wp-json/open-book-recipes/v1/recipes/<id>`: full recipe data, including metadata-backed ingredients, steps, times, details, nutrition and taxonomy term IDs.

Both endpoints require WordPress authentication. Published recipes can be read by authenticated users. Draft and pending recipes are included only when the authenticated user has `edit_post` permission for each recipe. The list endpoint filters inaccessible non-published posts before calculating totals and pages.

List query parameters are optional: `search` (title only), `ingredient`, `mealtime` (term ID or slug), `cuisine` (term ID or slug), `status` (`publish`, `draft`, `pending`, or `any`; defaults to `publish`), `per_page` (1–100; defaults to 20), and `page` (defaults to 1). The response contains `recipes`, `total`, `pages`, `page`, and `per_page`. List entries intentionally omit full ingredients and steps.

The single-recipe response includes the post fields `id`, `title`, `status`, `link`, `content`, `excerpt`, `featured_media`, and `gallery_ids`, plus a `recipe` object containing `components`, `steps`, `notes`, `times`, `details`, `nutrition_titles`, `nutrition_amounts`, and `taxonomies`. Stored time values are returned using the existing `prepHrs`, `prepMins`, `cookHrs`, `cookMins`, `totalHrs`, and `totalMins` keys.

Unknown IDs and IDs belonging to another post type return 404. A caller without permission to read a non-published recipe receives 403; the endpoint does not return its content.
