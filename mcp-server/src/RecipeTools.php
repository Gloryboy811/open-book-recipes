<?php

declare(strict_types=1);

use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;

/**
 * MCP tools that delegate all recipe persistence to the WordPress REST API.
 *
 * create_recipe and update_recipe take structured parameters with a full
 * nested JSON Schema (see the #[Schema] definitions below) instead of an
 * opaque JSON string. MCP clients previously had to guess the recipe shape,
 * which led to ingredients being dumped into the post content or omitted
 * entirely. Payloads are additionally validated and normalised by
 * RecipePayload, which rejects incomplete recipes with actionable errors.
 */
final class RecipeTools
{
    /** @var array<string, mixed> */
    private const COMPONENTS_SCHEMA = array(
        'type' => 'array',
        'minItems' => 1,
        'description' => 'Ingredient groups (required when creating a recipe). Every ingredient of the recipe must be listed here, '
            . 'grouped by component (for example "Main", "Sauce", "Batter"). '
            . 'Never put ingredients in the "content" field instead.',
        'items' => array(
            'type' => 'object',
            'additionalProperties' => false,
            'required' => array('title', 'ingredients'),
            'properties' => array(
                'title' => array(
                    'type' => 'string',
                    'minLength' => 1,
                    'description' => 'Component name, for example "Main" or "Apple cream".',
                ),
                'ingredients' => array(
                    'type' => 'array',
                    'minItems' => 1,
                    'description' => 'Ingredients in this component. Must not be empty.',
                    'items' => array(
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => array('title', 'amount', 'denom', 'extra'),
                        'properties' => array(
                            'title' => array(
                                'type' => 'string',
                                'minLength' => 1,
                                'description' => 'Ingredient name only, for example "Chicken thighs".',
                            ),
                            'amount' => array(
                                'type' => 'string',
                                'description' => 'Quantity as a string, for example "600", "1" or "1/2". May be "" if unquantified.',
                            ),
                            'denom' => array(
                                'type' => 'string',
                                'description' => 'Unit, for example "g", "ml", "tbsp", "tsp". May be "" for countable items.',
                            ),
                            'extra' => array(
                                'type' => 'string',
                                'description' => 'Preparation note, for example "boneless, finely chopped". May be "".',
                            ),
                        ),
                    ),
                ),
            ),
        ),
    );

    /** @var array<string, mixed> */
    private const STEPS_SCHEMA = array(
        'type' => 'array',
        'minItems' => 1,
        'description' => 'Method instructions (required when creating a recipe), one plain-text step per array entry, in order. '
            . 'Never put the method in the "content" field instead.',
        'items' => array(
            'type' => 'string',
            'minLength' => 1,
            'description' => 'One instruction step.',
        ),
    );

    /** @var array<string, mixed> */
    private const TIMES_SCHEMA = array(
        'type' => 'object',
        'additionalProperties' => false,
        'description' => 'Preparation/cooking times. Only these exact keys are accepted: '
            . 'prepHrs, prepMins, cookHrs, cookMins, totalHrs, totalMins. '
            . 'Do not use "prep" or "cook". Omit the whole object if times are unknown.',
        'properties' => array(
            'prepHrs' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Preparation time, hours part.'),
            'prepMins' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Preparation time, minutes part.'),
            'cookHrs' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Cooking time, hours part.'),
            'cookMins' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Cooking time, minutes part.'),
            'totalHrs' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Total time, hours part.'),
            'totalMins' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Total time, minutes part.'),
        ),
    );

    /** @var array<string, mixed> */
    private const DETAILS_SCHEMA = array(
        'type' => 'object',
        'additionalProperties' => false,
        'description' => 'Recipe details. Only these exact keys are accepted: cals, serves, url, difficulty. '
            . 'The servings key is "serves", not "servings". Omit the whole object if unknown.',
        'properties' => array(
            'cals' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Calories per serving.'),
            'serves' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Number of servings.'),
            'url' => array('type' => 'string', 'description' => 'Source URL, if any.'),
            'difficulty' => array('type' => 'string', 'description' => 'Difficulty, for example "Easy".'),
        ),
    );

    /** @var array<string, mixed> */
    private const TAXONOMIES_SCHEMA = array(
        'type' => 'object',
        'additionalProperties' => false,
        'description' => 'Existing mealtime/cuisine term IDs or slugs. Terms are never created implicitly; '
            . 'omit a taxonomy rather than guessing a slug that may not exist.',
        'properties' => array(
            'mealtime' => array(
                'type' => 'array',
                'description' => 'Existing mealtime term IDs or slugs, for example ["dinner"].',
                'items' => array('type' => array('string', 'integer')),
            ),
            'cuisine' => array(
                'type' => 'array',
                'description' => 'Existing cuisine term IDs or slugs, for example ["italian"].',
                'items' => array('type' => array('string', 'integer')),
            ),
        ),
    );

    /**
     * Create a recipe in WordPress.
     *
     * @param string $title Recipe title.
     * @param array  $components Ingredient groups; required unless legacy recipe_json is used.
     * @param array  $steps Method instructions; required unless legacy recipe_json is used.
     *
     * @throws ToolCallException When the recipe payload or WordPress request fails.
     */
    #[McpTool(
        name: 'create_recipe',
        title: 'Create a recipe',
        description: 'Create a recipe in the connected Open Book Recipes WordPress site. '
            . 'IMPORTANT: ingredients MUST go in "components" and method instructions MUST go in "steps". '
            . '"content" is only a short 1-2 sentence introduction and must never contain the ingredient list or method. '
            . 'Both components (with at least one ingredient each) and steps are required; incomplete recipes are rejected with an explanation. '
            . 'New recipes are drafts by default; only use "publish" when asked. '
            . 'The full created recipe is returned so you can verify every field landed in the right place. '
            . 'The legacy "recipe_json" string parameter is deprecated: do not use it for new calls.',
        meta: array('securitySchemes' => array(array('type' => 'oauth2', 'scopes' => array('recipes:create'))))
    )]
    public function createRecipe(
        #[Schema(description: 'Recipe title.')]
        string $title,
        #[Schema(definition: self::COMPONENTS_SCHEMA)]
        array $components = array(),
        #[Schema(definition: self::STEPS_SCHEMA)]
        array $steps = array(),
        #[Schema(enum: array('draft', 'pending', 'publish'), description: 'Post status. Defaults to draft; only publish when the user asked for a published recipe.')]
        string $status = 'draft',
        #[Schema(description: 'Optional short introduction only (1-2 sentences). NEVER put ingredients or method steps here; they belong in components and steps.')]
        string $content = '',
        #[Schema(description: 'Optional one-sentence archive excerpt.')]
        string $excerpt = '',
        #[Schema(description: 'Optional recipe notes shown after the steps.')]
        string $notes = '',
        #[Schema(definition: self::TIMES_SCHEMA)]
        array $times = array(),
        #[Schema(definition: self::DETAILS_SCHEMA)]
        array $details = array(),
        #[Schema(definition: self::TAXONOMIES_SCHEMA)]
        array $taxonomies = array(),
        #[Schema(description: 'Nutrition labels, for example ["Protein","Carbohydrates"]. Send together with nutrition_amounts, same length, or omit both.', items: array('type' => 'string'))]
        array $nutrition_titles = array(),
        #[Schema(description: 'Nutrition values matching nutrition_titles, for example ["42 g","12 g"].', items: array('type' => 'string'))]
        array $nutrition_amounts = array(),
        #[Schema(description: 'Existing WordPress image attachment ID for the featured image. Omit if none.')]
        ?int $featured_media = null,
        #[Schema(description: 'Existing WordPress image attachment IDs for the gallery.', items: array('type' => 'integer', 'minimum' => 0))]
        array $gallery_ids = array(),
        #[Schema(description: 'Optional idempotency key (max 200 chars). Reuse the same key when retrying the same create after a timeout to avoid duplicates.', maxLength: 200)]
        string $idempotency_key = '',
        #[Schema(description: 'DEPRECATED legacy parameter: the whole recipe as a JSON string. Do not use for new calls; use components, steps, times and details instead. If supplied, components/steps must be omitted.')]
        string $recipe_json = ''
    ): array {
        $title = trim($title);
        if ('' === $title) {
            throw new ToolCallException('A recipe title is required.');
        }
        if (!in_array($status, array('draft', 'pending', 'publish'), true)) {
            throw new ToolCallException('Status must be draft, pending or publish.');
        }
        if (strlen($idempotency_key) > 200) {
            throw new ToolCallException('idempotency_key must be 200 characters or fewer.');
        }

        $recipe = $this->buildRecipePayload(
            $components, $steps, $notes, $times, $details, $taxonomies,
            $nutrition_titles, $nutrition_amounts, $featured_media, $gallery_ids,
            $recipe_json, false
        );

        $payload = array(
            'title' => $title,
            'content' => $content,
            'excerpt' => $excerpt,
            'status' => $status,
            'recipe' => $recipe,
        );

        $headers = array();
        if ('' !== trim($idempotency_key)) {
            $headers[] = 'Idempotency-Key: ' . trim($idempotency_key);
        }

        $result = $this->wordpressRequest('POST', $this->recipesUrl(), $payload, $headers);
        if (empty($result['id'])) {
            throw new ToolCallException('WordPress returned an unexpected recipe response.');
        }

        return $this->fullRecipeOrSummary($result, $title, $status);
    }

    /**
     * Update an existing recipe in WordPress (partial update).
     *
     * Only the fields supplied are changed. Use this to repair a recipe that
     * was created with missing ingredients, steps, times or details instead
     * of creating a duplicate.
     *
     * @throws ToolCallException When the payload or WordPress request fails.
     */
    #[McpTool(
        name: 'update_recipe',
        title: 'Update a recipe',
        description: 'Update an existing recipe by ID. Partial update: only supplied fields change, omitted fields keep their current values. '
            . 'Use this to fix a recipe whose ingredients, steps, times or details landed in the wrong place or were left blank, instead of creating a duplicate. '
            . 'Ingredients belong in "components" and method instructions in "steps"; "content" is only a short introduction. '
            . 'When components or steps are supplied they replace the existing ones completely and must be non-empty. '
            . 'The full updated recipe is returned for verification.',
        meta: array('securitySchemes' => array(array('type' => 'oauth2', 'scopes' => array('recipes:create'))))
    )]
    public function updateRecipe(
        #[Schema(description: 'ID of the recipe to update.')]
        int $id,
        #[Schema(description: 'New recipe title. Omit to keep the current title.')]
        ?string $title = null,
        #[Schema(definition: self::COMPONENTS_SCHEMA)]
        ?array $components = null,
        #[Schema(definition: self::STEPS_SCHEMA)]
        ?array $steps = null,
        #[Schema(enum: array('draft', 'pending', 'publish'), description: 'New post status. Omit to keep the current status.')]
        ?string $status = null,
        #[Schema(description: 'New short introduction only. NEVER put ingredients or method steps here. Omit to keep the current content.')]
        ?string $content = null,
        #[Schema(description: 'New one-sentence archive excerpt. Omit to keep the current excerpt.')]
        ?string $excerpt = null,
        #[Schema(description: 'New recipe notes. Omit to keep the current notes.')]
        ?string $notes = null,
        #[Schema(definition: self::TIMES_SCHEMA)]
        ?array $times = null,
        #[Schema(definition: self::DETAILS_SCHEMA)]
        ?array $details = null,
        #[Schema(definition: self::TAXONOMIES_SCHEMA)]
        ?array $taxonomies = null,
        #[Schema(description: 'Replacement nutrition labels. Send together with nutrition_amounts, same length.', items: array('type' => 'string'))]
        ?array $nutrition_titles = null,
        #[Schema(description: 'Replacement nutrition values matching nutrition_titles.', items: array('type' => 'string'))]
        ?array $nutrition_amounts = null,
        #[Schema(description: 'Existing WordPress image attachment ID for the featured image; 0 removes it. Omit to keep the current image.')]
        ?int $featured_media = null,
        #[Schema(description: 'Replacement gallery image attachment IDs; an empty array clears the gallery. Omit to keep the current gallery.', items: array('type' => 'integer', 'minimum' => 0))]
        ?array $gallery_ids = null
    ): array {
        if ($id < 1) {
            throw new ToolCallException('Recipe ID must be a positive integer.');
        }
        if (null !== $status && !in_array($status, array('draft', 'pending', 'publish'), true)) {
            throw new ToolCallException('Status must be draft, pending or publish.');
        }
        if (null !== $title && '' === trim($title)) {
            throw new ToolCallException('A recipe title cannot be empty; omit title to keep the current one.');
        }

        $payload = array();
        if (null !== $title) {
            $payload['title'] = trim($title);
        }
        if (null !== $content) {
            $payload['content'] = $content;
        }
        if (null !== $excerpt) {
            $payload['excerpt'] = $excerpt;
        }
        if (null !== $status) {
            $payload['status'] = $status;
        }

        $recipe = $this->buildRecipePayload(
            $components, $steps, $notes, $times, $details, $taxonomies,
            $nutrition_titles, $nutrition_amounts, $featured_media, $gallery_ids,
            '', true
        );
        if (array() !== $recipe) {
            $payload['recipe'] = $recipe;
        }
        if (array() === $payload) {
            throw new ToolCallException(
                'Nothing to update: supply at least one field to change (for example components, steps, times or details).'
            );
        }

        $result = $this->wordpressRequest('PUT', $this->recipesUrl() . '/' . $id, $payload);
        if (empty($result['id'])) {
            throw new ToolCallException('WordPress returned an unexpected recipe response.');
        }

        return $this->fullRecipeOrSummary($result, (string) ($result['title'] ?? ''), (string) ($result['status'] ?? ''));
    }

    /**
     * Upload an image to the WordPress media library.
     *
     * @throws ToolCallException When the image is invalid or the upload fails.
     */
    #[McpTool(
        name: 'upload_image',
        title: 'Upload an image',
        description: 'Upload an image to the WordPress media library and return its attachment ID and URL. '
            . 'Workflow: upload the image FIRST, then pass the returned id as "featured_media" (or in "gallery_ids") '
            . 'to create_recipe, or use update_recipe to attach it to an existing recipe. '
            . 'Send a cropped/resized web-sized image (around 1600px on the long edge, JPEG/PNG/WebP/GIF, max 10 MB decoded), '
            . 'not a full camera original: base64 inflates the payload by a third and very large payloads may time out. '
            . 'Always supply meaningful alt_text describing the dish.',
        meta: array('securitySchemes' => array(array('type' => 'oauth2', 'scopes' => array('recipes:create'))))
    )]
    public function uploadImage(
        #[Schema(description: 'Image bytes, base64-encoded. A data: URI prefix is also accepted. Crop/resize first; max 10 MB decoded.')]
        string $data_base64,
        #[Schema(description: 'Filename with extension matching the image, for example "parsnip-chicken-livers.jpg".')]
        string $filename,
        #[Schema(description: 'Alt text describing the image for accessibility, for example "Parsnip and chicken livers with apple cream on a plate".')]
        string $alt_text = '',
        #[Schema(description: 'Optional media library title. Defaults to the filename.')]
        string $title = '',
        #[Schema(description: 'Optional image caption.')]
        string $caption = ''
    ): array {
        try {
            $image = RecipePayload::validateImageUpload($data_base64, $filename);
        } catch (InvalidArgumentException $exception) {
            throw new ToolCallException($exception->getMessage());
        }

        $result = $this->wordpressRequest(
            'POST',
            $this->mediaUrl(),
            array(
                'filename' => $image['filename'],
                'data_base64' => $image['data_base64'],
                'alt_text' => $alt_text,
                'title' => $title,
                'caption' => $caption,
            ),
            array(),
            60
        );
        if (empty($result['id'])) {
            throw new ToolCallException('WordPress returned an unexpected media upload response.');
        }

        return $result;
    }

    /**
     * Read a recipe by ID, including drafts the connected WordPress user may edit.
     *
     * @throws ToolCallException When the recipe is missing or WordPress rejects access.
     */
    #[McpTool(
        name: 'get_recipe',
        title: 'Get a recipe',
        description: 'Read the complete recipe by WordPress recipe ID, including drafts only when the connected WordPress account is allowed to edit that recipe. Use it after creating or updating a recipe to verify ingredients, steps, times and details are present.',
        meta: array('securitySchemes' => array(array('type' => 'oauth2', 'scopes' => array('recipes:create'))))
    )]
    public function getRecipe(
        #[Schema(description: 'WordPress recipe ID.')]
        int $id
    ): array
    {
        if ($id < 1) {
            throw new ToolCallException('Recipe ID must be a positive integer.');
        }
        $result = $this->wordpressRequest('GET', $this->recipesUrl() . '/' . $id);
        if (empty($result['id'])) {
            throw new ToolCallException('WordPress returned an unexpected recipe response.');
        }
        return $result;
    }

    /**
     * Search and list recipes. Ingredient searches match stored recipe component data.
     *
     * @throws ToolCallException When the search parameters or WordPress request fails.
     */
    #[McpTool(
        name: 'list_recipes',
        title: 'List recipes',
        description: 'Search recipes by title, ingredient, mealtime or cuisine. Returns paginated summaries only. Status defaults to publish; draft and pending results are returned only when the connected WordPress account can edit each recipe.',
        meta: array('securitySchemes' => array(array('type' => 'oauth2', 'scopes' => array('recipes:create'))))
    )]
    public function listRecipes(
        #[Schema(description: 'Search recipe titles.')]
        ?string $search = null,
        #[Schema(description: 'Search stored ingredient data.')]
        ?string $ingredient = null,
        #[Schema(description: 'Existing mealtime term ID or slug.')]
        ?string $mealtime = null,
        #[Schema(description: 'Existing cuisine term ID or slug.')]
        ?string $cuisine = null,
        #[Schema(enum: array('publish', 'draft', 'pending', 'any'), description: 'Post status filter. Defaults to publish.')]
        string $status = 'publish',
        #[Schema(description: 'Results per page, 1-100.', minimum: 1, maximum: 100)]
        int $per_page = 20,
        #[Schema(description: 'Page number.', minimum: 1)]
        int $page = 1
    ): array {
        if (!in_array($status, array('publish', 'draft', 'pending', 'any'), true)) {
            throw new ToolCallException('Status must be publish, draft, pending or any.');
        }
        if ($per_page < 1 || $per_page > 100) {
            throw new ToolCallException('per_page must be between 1 and 100.');
        }
        if ($page < 1) {
            throw new ToolCallException('page must be at least 1.');
        }

        $params = array(
            'status' => $status,
            'per_page' => $per_page,
            'page' => $page,
        );
        foreach (array('search' => $search, 'ingredient' => $ingredient, 'mealtime' => $mealtime, 'cuisine' => $cuisine) as $key => $value) {
            if (null !== $value && '' !== trim($value)) {
                $params[$key] = trim($value);
            }
        }
        $url = $this->recipesUrl() . '?' . http_build_query($params);
        $result = $this->wordpressRequest('GET', $url);
        if (!isset($result['recipes']) || !is_array($result['recipes'])) {
            throw new ToolCallException('WordPress returned an unexpected recipe list response.');
        }
        return $result;
    }

    /**
     * Assemble and validate the recipe payload from structured parameters,
     * or from the deprecated legacy recipe_json string.
     *
     * In partial mode (updates) null means "leave unchanged" and is omitted.
     * In create mode empty optional collections are omitted, but components
     * and steps are always required.
     *
     * @return array<string, mixed>
     */
    private function buildRecipePayload(
        ?array $components,
        ?array $steps,
        ?string $notes,
        ?array $times,
        ?array $details,
        ?array $taxonomies,
        ?array $nutritionTitles,
        ?array $nutritionAmounts,
        ?int $featuredMedia,
        ?array $galleryIds,
        string $recipeJson,
        bool $partial
    ): array {
        try {
            if ('' !== trim($recipeJson)) {
                if (!empty($components) || !empty($steps)) {
                    throw new InvalidArgumentException(
                        'Send either the structured "components"/"steps" parameters or the deprecated "recipe_json", not both. '
                        . 'Prefer components and steps.'
                    );
                }
                try {
                    $decodedObject = json_decode($recipeJson, false, 512, JSON_THROW_ON_ERROR);
                    $recipe = json_decode($recipeJson, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new InvalidArgumentException(
                        'recipe_json must contain valid JSON. Prefer the structured components/steps parameters instead.'
                    );
                }
                if (!is_object($decodedObject) || !is_array($recipe)) {
                    throw new InvalidArgumentException('recipe_json must be a JSON object, not an array or scalar.');
                }

                return RecipePayload::normalize($recipe, $partial);
            }

            $recipe = array();
            if ($partial) {
                if (null !== $components) {
                    $recipe['components'] = $components;
                }
                if (null !== $steps) {
                    $recipe['steps'] = $steps;
                }
                if (null !== $notes) {
                    $recipe['notes'] = $notes;
                }
                if (null !== $times) {
                    $recipe['times'] = $times;
                }
                if (null !== $details) {
                    $recipe['details'] = $details;
                }
                if (null !== $taxonomies) {
                    $recipe['taxonomies'] = $taxonomies;
                }
                if (null !== $nutritionTitles) {
                    $recipe['nutrition_titles'] = $nutritionTitles;
                }
                if (null !== $nutritionAmounts) {
                    $recipe['nutrition_amounts'] = $nutritionAmounts;
                }
                if (null !== $featuredMedia) {
                    $recipe['featured_media'] = $featuredMedia;
                }
                if (null !== $galleryIds) {
                    $recipe['gallery_ids'] = $galleryIds;
                }
            } else {
                $recipe['components'] = $components ?? array();
                $recipe['steps'] = $steps ?? array();
                if (null !== $notes && '' !== $notes) {
                    $recipe['notes'] = $notes;
                }
                if (!empty($times)) {
                    $recipe['times'] = $times;
                }
                if (!empty($details)) {
                    $recipe['details'] = $details;
                }
                if (!empty($taxonomies)) {
                    $recipe['taxonomies'] = $taxonomies;
                }
                if (!empty($nutritionTitles) || !empty($nutritionAmounts)) {
                    $recipe['nutrition_titles'] = $nutritionTitles ?? array();
                    $recipe['nutrition_amounts'] = $nutritionAmounts ?? array();
                }
                if (null !== $featuredMedia) {
                    $recipe['featured_media'] = $featuredMedia;
                }
                if (!empty($galleryIds)) {
                    $recipe['gallery_ids'] = $galleryIds;
                }
            }

            return RecipePayload::normalize($recipe, $partial);
        } catch (InvalidArgumentException $exception) {
            throw new ToolCallException($exception->getMessage());
        }
    }

    /**
     * Return the full stored recipe so the caller can verify every field,
     * falling back to the create/update summary if the read-back fails.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function fullRecipeOrSummary(array $result, string $title, string $status): array
    {
        if (isset($result['recipe']) && is_array($result['recipe'])) {
            return $result;
        }
        try {
            $full = $this->wordpressRequest('GET', $this->recipesUrl() . '/' . (int) $result['id']);
            if (!empty($full['id']) && isset($full['recipe']) && is_array($full['recipe'])) {
                return $full;
            }
        } catch (ToolCallException $exception) {
            // The write succeeded; a failed read-back must not turn it into an error.
        }

        return array(
            'id' => (int) $result['id'],
            'title' => isset($result['title']) ? (string) $result['title'] : $title,
            'status' => isset($result['status']) ? (string) $result['status'] : $status,
            'link' => isset($result['link']) ? (string) $result['link'] : '',
            'featured_media' => isset($result['featured_media']) ? (int) $result['featured_media'] : 0,
            'gallery_ids' => isset($result['gallery_ids']) && is_array($result['gallery_ids'])
                ? array_map('intval', $result['gallery_ids'])
                : array(),
        );
    }

    /** Build the collection endpoint URL from the configured creation endpoint. */
    private function recipesUrl(): string
    {
        $config = $this->getConfig();
        return rtrim($config['wordpress_api_url'], '/');
    }

    /** Media upload endpoint, sibling of the recipes collection endpoint. */
    private function mediaUrl(): string
    {
        return preg_replace('#/recipes$#', '/media', $this->recipesUrl()) ?? $this->recipesUrl() . '/media';
    }

    /**
     * Send an authenticated request to the WordPress recipe REST API.
     *
     * @param array<string, mixed>|null $payload
     * @param string[]                  $extraHeaders
     * @return array<string, mixed>
     */
    private function wordpressRequest(string $method, string $url, ?array $payload = null, array $extraHeaders = array(), int $timeout = 20): array
    {
        $config = $this->getConfig();
        $headers = array_merge(array(
            'Authorization: Basic ' . base64_encode(
                $config['wordpress_username'] . ':' . $config['wordpress_application_password']
            ),
            'Accept: application/json',
            'Connection: close',
        ), $extraHeaders);
        $options = array(
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
            'protocol_version' => 1.1,
        );
        if (null !== $payload) {
            $headers[] = 'Content-Type: application/json';
            $options['header'] = implode("\r\n", $headers);
            $options['content'] = json_encode($payload, JSON_THROW_ON_ERROR);
        }

        $context = stream_context_create(array('http' => $options));
        $responseBody = @file_get_contents($url, false, $context);
        $responseHeaders = isset($http_response_header) ? $http_response_header : array();
        $statusCode = 0;
        foreach ($responseHeaders as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches)) {
                $statusCode = (int) $matches[1];
            }
        }
        if (false === $responseBody || $statusCode < 200 || $statusCode >= 300) {
            $message = 'WordPress recipe request failed (HTTP ' . $statusCode . ').';
            if (is_string($responseBody) && '' !== $responseBody) {
                $error = json_decode($responseBody, true);
                if (is_array($error) && !empty($error['message']) && is_string($error['message'])) {
                    $message .= ' ' . $error['message'];
                }
            }
            throw new ToolCallException($message);
        }
        try {
            $result = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ToolCallException('WordPress returned an invalid JSON response.');
        }
        if (!is_array($result)) {
            throw new ToolCallException('WordPress returned an unexpected response.');
        }
        return $result;
    }

    /**
     * Load private server configuration.
     *
     * @return array<string, string>
     */
    private function getConfig(): array
    {
        $configFile = dirname(__DIR__) . '/config.php';

        if (!is_file($configFile) || !is_readable($configFile)) {
            throw new ToolCallException('MCP server configuration is missing.');
        }

        $config = require $configFile;

        if (
            !is_array($config) ||
            empty($config['wordpress_api_url']) ||
            empty($config['wordpress_username']) ||
            empty($config['wordpress_application_password'])
        ) {
            throw new ToolCallException('WordPress API credentials are not configured.');
        }

        return $config;
    }
}
