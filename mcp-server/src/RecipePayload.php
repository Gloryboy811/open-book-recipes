<?php

declare(strict_types=1);

/**
 * Validates and normalises a recipe payload before it is sent to WordPress.
 *
 * This exists because MCP clients (ChatGPT in particular) used to guess the
 * recipe shape: ingredients ended up in the post body, components were empty,
 * and plausible-but-wrong keys such as "servings" or "prep" were silently
 * stored as blank fields. Every problem found here raises an
 * InvalidArgumentException with a message that names the offending field and
 * the expected shape, so the calling model can correct itself and retry.
 * Common aliases are normalised instead of rejected.
 */
final class RecipePayload
{
    /** @var string[] */
    private const ALLOWED_KEYS = array(
        'components', 'steps', 'notes', 'times', 'details',
        'nutrition_titles', 'nutrition_amounts',
        'featured_media', 'gallery_ids', 'taxonomies',
    );

    /** @var array<string, string> */
    private const TIME_ALIASES = array(
        'prep' => 'prepMins',
        'prep_time' => 'prepMins',
        'prepTime' => 'prepMins',
        'cook' => 'cookMins',
        'cook_time' => 'cookMins',
        'cookTime' => 'cookMins',
        'total' => 'totalMins',
        'total_time' => 'totalMins',
        'totalTime' => 'totalMins',
    );

    /** @var string[] */
    private const TIME_KEYS = array('prepHrs', 'prepMins', 'cookHrs', 'cookMins', 'totalHrs', 'totalMins');

    /** @var array<string, string> */
    private const DETAIL_ALIASES = array(
        'servings' => 'serves',
        'serving' => 'serves',
        'calories' => 'cals',
        'kcal' => 'cals',
    );

    /** @var string[] */
    private const DETAIL_KEYS = array('cals', 'serves', 'url', 'difficulty');

    /** @var array<string, string> */
    private const INGREDIENT_ALIASES = array(
        'name' => 'title',
        'ingredient' => 'title',
        'quantity' => 'amount',
        'qty' => 'amount',
        'unit' => 'denom',
        'units' => 'denom',
        'denominator' => 'denom',
        'note' => 'extra',
        'notes' => 'extra',
        'preparation' => 'extra',
    );

    /** @var string[] */
    private const INGREDIENT_KEYS = array('title', 'amount', 'denom', 'extra');

    /**
     * Validate and normalise a recipe payload.
     *
     * @param array<string, mixed> $recipe  Raw recipe fields.
     * @param bool                 $partial When true (updates), components/steps
     *                                      may be omitted, but anything present
     *                                      must still be complete and valid.
     *
     * @return array<string, mixed> Normalised payload safe to send to WordPress.
     *
     * @throws InvalidArgumentException With an actionable message on any problem.
     */
    public static function normalize(array $recipe, bool $partial = false): array
    {
        $unknown = array_diff(array_keys($recipe), self::ALLOWED_KEYS);
        if ($unknown) {
            throw new InvalidArgumentException(
                'Unsupported recipe field(s): ' . implode(', ', $unknown) . '. '
                . 'Allowed fields are: ' . implode(', ', self::ALLOWED_KEYS) . '. '
                . 'Ingredients belong in "components" and method instructions in "steps", '
                . 'not in the post content.'
            );
        }

        $normalized = array();

        if (array_key_exists('components', $recipe) || !$partial) {
            $normalized['components'] = self::normalizeComponents($recipe['components'] ?? null);
        }
        if (array_key_exists('steps', $recipe) || !$partial) {
            $normalized['steps'] = self::normalizeSteps($recipe['steps'] ?? null);
        }
        if (array_key_exists('notes', $recipe)) {
            if (!is_string($recipe['notes'])) {
                throw new InvalidArgumentException('"notes" must be a string.');
            }
            $normalized['notes'] = $recipe['notes'];
        }
        if (array_key_exists('times', $recipe)) {
            $normalized['times'] = self::normalizeTimes($recipe['times']);
        }
        if (array_key_exists('details', $recipe)) {
            $normalized['details'] = self::normalizeDetails($recipe['details']);
        }

        $hasTitles = array_key_exists('nutrition_titles', $recipe);
        $hasAmounts = array_key_exists('nutrition_amounts', $recipe);
        if ($hasTitles xor $hasAmounts) {
            throw new InvalidArgumentException(
                'Send "nutrition_titles" and "nutrition_amounts" together, with the same number of entries in each, or omit both.'
            );
        }
        if ($hasTitles) {
            $titles = self::normalizeStringList($recipe['nutrition_titles'], 'nutrition_titles');
            $amounts = self::normalizeStringList($recipe['nutrition_amounts'], 'nutrition_amounts');
            if (count($titles) !== count($amounts)) {
                throw new InvalidArgumentException(
                    '"nutrition_titles" and "nutrition_amounts" must have the same number of entries '
                    . '(got ' . count($titles) . ' titles and ' . count($amounts) . ' amounts).'
                );
            }
            $normalized['nutrition_titles'] = $titles;
            $normalized['nutrition_amounts'] = $amounts;
        }

        if (array_key_exists('featured_media', $recipe)) {
            $normalized['featured_media'] = self::normalizeMediaId($recipe['featured_media'], 'featured_media');
        }
        if (array_key_exists('gallery_ids', $recipe)) {
            if (!is_array($recipe['gallery_ids'])) {
                throw new InvalidArgumentException('"gallery_ids" must be an array of image attachment IDs.');
            }
            $normalized['gallery_ids'] = array_map(
                static fn ($id): int => self::normalizeMediaId($id, 'gallery_ids'),
                array_values($recipe['gallery_ids'])
            );
        }
        if (array_key_exists('taxonomies', $recipe)) {
            $normalized['taxonomies'] = self::normalizeTaxonomies($recipe['taxonomies']);
        }

        return $normalized;
    }

    /**
     * @return array<int, array{title: string, ingredients: array<int, array{title: string, amount: string, denom: string, extra: string}>}>
     */
    private static function normalizeComponents(mixed $components): array
    {
        if (!is_array($components) || array() === $components) {
            throw new InvalidArgumentException(
                '"components" must be a non-empty array of ingredient groups, for example '
                . '[{"title":"Main","ingredients":[{"title":"Chicken thighs","amount":"600","denom":"g","extra":""}]}]. '
                . 'Do not put ingredients in the post content instead.'
            );
        }

        $normalized = array();
        foreach (array_values($components) as $index => $component) {
            $label = 'components[' . $index . ']';
            if (!is_array($component)) {
                throw new InvalidArgumentException(
                    $label . ' must be an object with "title" and "ingredients", for example '
                    . '{"title":"Main","ingredients":[{"title":"Salt","amount":"1","denom":"tsp","extra":""}]}.'
                );
            }
            if (isset($component['name']) && !isset($component['title'])) {
                $component['title'] = $component['name'];
                unset($component['name']);
            }
            $unknown = array_diff(array_keys($component), array('title', 'ingredients'));
            if ($unknown) {
                throw new InvalidArgumentException(
                    $label . ' has unsupported field(s): ' . implode(', ', $unknown)
                    . '. A component only has "title" and "ingredients".'
                );
            }
            $title = $component['title'] ?? 'Main';
            if (!is_scalar($title) || '' === trim((string) $title)) {
                $title = 'Main';
            }
            $ingredients = $component['ingredients'] ?? null;
            if (!is_array($ingredients) || array() === $ingredients) {
                throw new InvalidArgumentException(
                    $label . ' ("' . $title . '") must contain a non-empty "ingredients" array. '
                    . 'Each ingredient needs "title", "amount", "denom" and "extra" (amount/denom/extra may be empty strings).'
                );
            }

            $normalizedIngredients = array();
            foreach (array_values($ingredients) as $ingredientIndex => $ingredient) {
                $normalizedIngredients[] = self::normalizeIngredient(
                    $ingredient,
                    $label . '.ingredients[' . $ingredientIndex . ']'
                );
            }
            $normalized[] = array(
                'title' => trim((string) $title),
                'ingredients' => $normalizedIngredients,
            );
        }

        return $normalized;
    }

    /**
     * @return array{title: string, amount: string, denom: string, extra: string}
     */
    private static function normalizeIngredient(mixed $ingredient, string $label): array
    {
        if (is_string($ingredient)) {
            throw new InvalidArgumentException(
                $label . ' must be an object, not a plain string. Split "' . $ingredient . '" into '
                . '{"title":"...","amount":"...","denom":"...","extra":"..."}, '
                . 'for example {"title":"Chicken thighs","amount":"600","denom":"g","extra":"boneless"}.'
            );
        }
        if (!is_array($ingredient)) {
            throw new InvalidArgumentException(
                $label . ' must be an object with "title", "amount", "denom" and "extra".'
            );
        }

        foreach (self::INGREDIENT_ALIASES as $alias => $canonical) {
            if (isset($ingredient[$alias]) && !isset($ingredient[$canonical])) {
                $ingredient[$canonical] = $ingredient[$alias];
            }
            unset($ingredient[$alias]);
        }
        $unknown = array_diff(array_keys($ingredient), self::INGREDIENT_KEYS);
        if ($unknown) {
            throw new InvalidArgumentException(
                $label . ' has unsupported field(s): ' . implode(', ', $unknown)
                . '. An ingredient only has "title", "amount", "denom" and "extra" '
                . '(use "title" for the name, "amount" for the quantity, "denom" for the unit).'
            );
        }

        $normalized = array();
        foreach (self::INGREDIENT_KEYS as $field) {
            $value = $ingredient[$field] ?? '';
            if (!is_scalar($value)) {
                throw new InvalidArgumentException($label . '.' . $field . ' must be a string.');
            }
            $normalized[$field] = trim((string) $value);
        }
        if ('' === $normalized['title']) {
            throw new InvalidArgumentException(
                $label . ' is missing its ingredient "title" (the ingredient name). '
                . 'Every ingredient needs a title; amount, denom and extra may be empty strings.'
            );
        }

        return $normalized;
    }

    /**
     * @return string[]
     */
    private static function normalizeSteps(mixed $steps): array
    {
        if (!is_array($steps) || array() === $steps) {
            throw new InvalidArgumentException(
                '"steps" must be a non-empty array of instruction strings, one step per string, '
                . 'for example ["Season the chicken.","Brown it in a hot pan."]. '
                . 'Do not put the method in the post content instead.'
            );
        }

        $normalized = array();
        foreach (array_values($steps) as $index => $step) {
            if (!is_string($step) || '' === trim($step)) {
                throw new InvalidArgumentException(
                    'steps[' . $index . '] must be a non-empty instruction string. '
                    . 'Send one plain-text instruction per array entry, not objects or empty strings.'
                );
            }
            $normalized[] = trim($step);
        }

        return $normalized;
    }

    /**
     * @return array<string, int>
     */
    private static function normalizeTimes(mixed $times): array
    {
        if (!is_array($times)) {
            throw new InvalidArgumentException(
                '"times" must be an object using only these keys: ' . implode(', ', self::TIME_KEYS) . '.'
            );
        }
        foreach (self::TIME_ALIASES as $alias => $canonical) {
            if (isset($times[$alias]) && !isset($times[$canonical])) {
                $times[$canonical] = $times[$alias];
            }
            unset($times[$alias]);
        }
        $unknown = array_diff(array_keys($times), self::TIME_KEYS);
        if ($unknown) {
            throw new InvalidArgumentException(
                '"times" has unsupported key(s): ' . implode(', ', $unknown)
                . '. Allowed keys are: ' . implode(', ', self::TIME_KEYS)
                . ' (for example use "prepMins", not "prep").'
            );
        }

        $normalized = array();
        foreach ($times as $field => $value) {
            $normalized[$field] = self::normalizeNonNegativeInt($value, 'times.' . $field);
        }

        return $normalized;
    }

    /**
     * @return array<string, int|string>
     */
    private static function normalizeDetails(mixed $details): array
    {
        if (!is_array($details)) {
            throw new InvalidArgumentException(
                '"details" must be an object using only these keys: ' . implode(', ', self::DETAIL_KEYS) . '.'
            );
        }
        foreach (self::DETAIL_ALIASES as $alias => $canonical) {
            if (isset($details[$alias]) && !isset($details[$canonical])) {
                $details[$canonical] = $details[$alias];
            }
            unset($details[$alias]);
        }
        $unknown = array_diff(array_keys($details), self::DETAIL_KEYS);
        if ($unknown) {
            throw new InvalidArgumentException(
                '"details" has unsupported key(s): ' . implode(', ', $unknown)
                . '. Allowed keys are: ' . implode(', ', self::DETAIL_KEYS)
                . ' (for example use "serves", not "servings").'
            );
        }

        $normalized = array();
        foreach ($details as $field => $value) {
            if ('cals' === $field || 'serves' === $field) {
                $normalized[$field] = '' === $value ? '' : self::normalizeNonNegativeInt($value, 'details.' . $field);
            } else {
                if (!is_scalar($value)) {
                    throw new InvalidArgumentException('details.' . $field . ' must be a string.');
                }
                $normalized[$field] = trim((string) $value);
            }
        }

        return $normalized;
    }

    /**
     * @return string[]
     */
    private static function normalizeStringList(mixed $values, string $field): array
    {
        if (!is_array($values)) {
            throw new InvalidArgumentException('"' . $field . '" must be an array of strings.');
        }
        $normalized = array();
        foreach (array_values($values) as $index => $value) {
            if (!is_scalar($value)) {
                throw new InvalidArgumentException($field . '[' . $index . '] must be a string.');
            }
            $normalized[] = trim((string) $value);
        }

        return $normalized;
    }

    private static function normalizeMediaId(mixed $value, string $field): int
    {
        if (!is_numeric($value) || (int) $value != $value || (int) $value < 0) {
            throw new InvalidArgumentException(
                '"' . $field . '" must be an existing WordPress image attachment ID (a non-negative integer).'
            );
        }

        return (int) $value;
    }

    /**
     * @return array<string, array<int, int|string>>
     */
    private static function normalizeTaxonomies(mixed $taxonomies): array
    {
        if (!is_array($taxonomies)) {
            throw new InvalidArgumentException(
                '"taxonomies" must be an object like {"mealtime":["dinner"],"cuisine":["italian"]}.'
            );
        }
        $unknown = array_diff(array_keys($taxonomies), array('mealtime', 'cuisine'));
        if ($unknown) {
            throw new InvalidArgumentException(
                '"taxonomies" has unsupported key(s): ' . implode(', ', $unknown)
                . '. Only "mealtime" and "cuisine" are supported, with existing term IDs or slugs.'
            );
        }

        $normalized = array();
        foreach ($taxonomies as $taxonomy => $terms) {
            if (!is_array($terms)) {
                throw new InvalidArgumentException(
                    'taxonomies.' . $taxonomy . ' must be an array of existing term IDs or slugs.'
                );
            }
            $normalizedTerms = array();
            foreach (array_values($terms) as $term) {
                if (!is_scalar($term) || '' === trim((string) $term)) {
                    throw new InvalidArgumentException(
                        'taxonomies.' . $taxonomy . ' entries must be existing term IDs or slugs.'
                    );
                }
                $normalizedTerms[] = is_numeric($term) ? (int) $term : trim((string) $term);
            }
            $normalized[$taxonomy] = $normalizedTerms;
        }

        return $normalized;
    }

    private static function normalizeNonNegativeInt(mixed $value, string $field): int
    {
        if (!is_numeric($value) || (int) $value != $value || (int) $value < 0) {
            throw new InvalidArgumentException($field . ' must be a non-negative whole number.');
        }

        return (int) $value;
    }

    /** Maximum decoded image size accepted by upload_image (10 MB). */
    public const MAX_IMAGE_BYTES = 10485760;

    /** @var array<string, string[]> */
    private const IMAGE_MIME_EXTENSIONS = array(
        'image/jpeg' => array('jpg', 'jpeg'),
        'image/png' => array('png'),
        'image/webp' => array('webp'),
        'image/gif' => array('gif'),
    );

    /**
     * Validate an image upload before it is sent to WordPress.
     *
     * @return array{data_base64: string, filename: string, mime_type: string, size: int}
     *         Cleaned base64 (no data: URI prefix), sanitised filename,
     *         detected mime type and decoded size in bytes.
     *
     * @throws InvalidArgumentException With an actionable message on any problem.
     */
    public static function validateImageUpload(string $dataBase64, string $filename): array
    {
        $data = trim($dataBase64);
        if (preg_match('#^data:([^;,]+)?(;base64)?,(.*)$#s', $data, $matches)) {
            $data = trim($matches[3]);
        }
        $data = preg_replace('/\s+/', '', $data) ?? '';
        if ('' === $data) {
            throw new InvalidArgumentException(
                '"data_base64" is required: send the image bytes base64-encoded (a data: URI prefix is also accepted).'
            );
        }
        // Reject oversize payloads before decoding: base64 inflates by ~4/3.
        if (strlen($data) > (int) ceil(self::MAX_IMAGE_BYTES * 4 / 3) + 1024) {
            throw new InvalidArgumentException(
                'Image is too large: the limit is 10 MB decoded. Crop or resize the photo first '
                . '(a web-sized image around 1600px on the long edge is plenty for a recipe).'
            );
        }
        if (!preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $data)) {
            throw new InvalidArgumentException('"data_base64" is not valid base64 data.');
        }
        $decoded = base64_decode($data, true);
        if (false === $decoded || '' === $decoded) {
            throw new InvalidArgumentException('"data_base64" could not be decoded as base64.');
        }
        if (strlen($decoded) > self::MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException(
                'Image is too large (' . round(strlen($decoded) / 1048576, 1) . ' MB decoded; limit is 10 MB). '
                . 'Crop or resize the photo first.'
            );
        }

        $imageInfo = @getimagesizefromstring($decoded);
        $mime = is_array($imageInfo) ? (string) ($imageInfo['mime'] ?? '') : '';
        if (!isset(self::IMAGE_MIME_EXTENSIONS[$mime])) {
            throw new InvalidArgumentException(
                'Only JPEG, PNG, WebP or GIF images can be uploaded'
                . ('' !== $mime ? ' (detected type: ' . $mime . ')' : ' (the data does not look like an image)')
                . '. Convert the file to JPEG or PNG and try again.'
            );
        }

        $cleanFilename = basename(trim($filename));
        $cleanFilename = preg_replace('/[^A-Za-z0-9._-]+/', '-', $cleanFilename) ?? '';
        $cleanFilename = trim(str_replace(array('-.', '.-'), '.', $cleanFilename), '.-');
        $extension = strtolower(pathinfo($cleanFilename, PATHINFO_EXTENSION));
        if ('' === $extension) {
            $stem = '' !== $cleanFilename ? $cleanFilename : 'recipe-image';
            $cleanFilename = $stem . '.' . self::IMAGE_MIME_EXTENSIONS[$mime][0];
        } elseif (!in_array($extension, self::IMAGE_MIME_EXTENSIONS[$mime], true)) {
            throw new InvalidArgumentException(
                'Filename extension ".' . $extension . '" does not match the image data (' . $mime . '). '
                . 'Rename the file to end in .' . self::IMAGE_MIME_EXTENSIONS[$mime][0] . ' or send the correct image.'
            );
        }
        if ('' === pathinfo($cleanFilename, PATHINFO_FILENAME)) {
            $cleanFilename = 'recipe-image.' . self::IMAGE_MIME_EXTENSIONS[$mime][0];
        }

        return array(
            'data_base64' => $data,
            'filename' => $cleanFilename,
            'mime_type' => $mime,
            'size' => strlen($decoded),
        );
    }
}
