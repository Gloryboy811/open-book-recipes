# Recipe REST API

Open Book Recipes exposes authenticated endpoints for creating, reading and updating recipes through the same persistence service used by the WordPress admin editor.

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

`recipe.components` and `recipe.steps` are **required** and must be non-empty: every component needs at least one ingredient, every ingredient needs a `title`, and every step must be a non-empty string. Incomplete recipes are rejected with a `400` message naming the offending field, rather than being stored with blank ingredients or steps. `content` is only a short introduction — ingredients belong in `recipe.components` and method instructions in `recipe.steps`.

Unknown fields (top-level, in `recipe`, or nested in components/ingredients/times/details/taxonomies) are also rejected with the allowed keys listed, so a wrong key can never silently store a blank value. A few common aliases are normalised instead of rejected: ingredient `name`/`quantity`/`unit`/`note` → `title`/`amount`/`denom`/`extra`, times `prep`/`cook`/`total` → `prepMins`/`cookMins`/`totalMins`, and details `servings`/`calories` → `serves`/`cals`.

The remaining recipe metadata fields are optional. Taxonomy values must refer to existing terms. The API does not create terms implicitly. Referenced media must be image attachments the authenticated user is allowed to edit/use.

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

A successful response contains the full stored recipe: `id`, `title`, `status`, public `link`, `content`, `excerpt`, `featured_media` ID, `gallery_ids`, and a `recipe` object with components, steps, notes, times, details, nutrition and taxonomies — the same shape as the single-recipe read below, so callers can verify every field landed in the right place.

## Scope

The API supports recipe creation, authenticated recipe reads and partial recipe updates (below). Image uploads are exposed through the media endpoint below. An MCP server should call this API rather than writing WordPress posts or metadata directly.


## Reading recipes

The authenticated read endpoints are:

- `GET /wp-json/open-book-recipes/v1/recipes`: paginated recipe summaries.
- `GET /wp-json/open-book-recipes/v1/recipes/<id>`: full recipe data, including metadata-backed ingredients, steps, times, details, nutrition and taxonomy term IDs.

Both endpoints require WordPress authentication. Published recipes can be read by authenticated users. Draft and pending recipes are included only when the authenticated user has `edit_post` permission for each recipe. The list endpoint filters inaccessible non-published posts before calculating totals and pages.

List query parameters are optional: `search` (title only), `ingredient`, `mealtime` (term ID or slug), `cuisine` (term ID or slug), `status` (`publish`, `draft`, `pending`, or `any`; defaults to `publish`), `per_page` (1–100; defaults to 20), and `page` (defaults to 1). The response contains `recipes`, `total`, `pages`, `page`, and `per_page`. List entries intentionally omit full ingredients and steps.

The single-recipe response includes the post fields `id`, `title`, `status`, `link`, `content`, `excerpt`, `featured_media`, and `gallery_ids`, plus a `recipe` object containing `components`, `steps`, `notes`, `times`, `details`, `nutrition_titles`, `nutrition_amounts`, and `taxonomies`. Stored time values are returned using the existing `prepHrs`, `prepMins`, `cookHrs`, `cookMins`, `totalHrs`, and `totalMins` keys.

Unknown IDs and IDs belonging to another post type return 404. A caller without permission to read a non-published recipe receives 403; the endpoint does not return its content.

## Updating a recipe

`PUT /wp-json/open-book-recipes/v1/recipes/<id>` (PATCH also works) partially updates a recipe. The authenticated user must be able to edit that specific recipe; publishing additionally requires the publish capability.

Send any subset of `title`, `content`, `excerpt`, `status` and `recipe`. Omitted fields keep their current values. Inside `recipe`, supplied `components`/`steps` replace the existing ones completely and must pass the same validation as creation; `times` and `details` are merged with the stored values, so a single field such as `details.serves` can be repaired on its own. `featured_media: 0` removes the featured image and `gallery_ids: []` clears the gallery.

This is the supported way to repair a recipe that was created with missing ingredients, steps, times or details, instead of creating a duplicate. A successful update returns the full stored recipe, in the same shape as the single-recipe read.

## Uploading an image

`POST /wp-json/open-book-recipes/v1/media` uploads an image to the media library. The authenticated user needs the `upload_files` capability.

Send JSON with `filename` and `data_base64` (required; a `data:` URI prefix is accepted), plus optional `alt_text`, `title` and `caption`. Only JPEG, PNG, WebP and GIF images up to 10 MB decoded are accepted. The detected mime type must match the filename extension; non-images, mismatched extensions and oversize payloads are rejected with a `400` message explaining what to fix. Crop or resize photos to a web-sized image (around 1600px on the long edge) before uploading.

A successful upload returns `201` with the attachment `id`, `url`, `alt_text`, `mime_type`, `width`, `height` and `filename`. Pass the returned `id` as `recipe.featured_media` (or in `recipe.gallery_ids`) when creating a recipe, or in an update to attach the image to an existing recipe.
