<?php

declare(strict_types=1);

/**
 * Standalone tests for RecipePayload. No test framework is required:
 *
 *     php tests/RecipePayloadTest.php
 *
 * Exits non-zero and prints every failure if anything regresses.
 */

require dirname(__DIR__) . '/src/RecipePayload.php';

$failures = array();
$checks = 0;

function check(string $name, callable $test): void
{
    global $failures, $checks;
    $checks++;
    try {
        $test();
    } catch (Throwable $exception) {
        $failures[] = $name . ': ' . $exception->getMessage();
    }
}

function assertSame(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $what . ' — expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function assertRejected(array $recipe, string $messagePart, bool $partial = false): void
{
    try {
        RecipePayload::normalize($recipe, $partial);
    } catch (InvalidArgumentException $exception) {
        if (!str_contains($exception->getMessage(), $messagePart)) {
            throw new RuntimeException(
                'rejected, but message "' . $exception->getMessage() . '" does not mention "' . $messagePart . '"'
            );
        }
        return;
    }
    throw new RuntimeException('payload was accepted but should have been rejected');
}

$valid = array(
    'components' => array(
        array(
            'title' => 'Main',
            'ingredients' => array(
                array('title' => 'Chicken thighs', 'amount' => '600', 'denom' => 'g', 'extra' => 'boneless'),
                array('title' => 'Salt', 'amount' => '', 'denom' => '', 'extra' => ''),
            ),
        ),
    ),
    'steps' => array('Season the chicken.', 'Brown it in a hot pan.'),
    'times' => array('prepMins' => 15, 'cookMins' => 25),
    'details' => array('serves' => 4, 'difficulty' => 'Easy'),
);

check('valid payload passes through unchanged', function () use ($valid): void {
    $normalized = RecipePayload::normalize($valid);
    assertSame('Chicken thighs', $normalized['components'][0]['ingredients'][0]['title'], 'ingredient title');
    assertSame(15, $normalized['times']['prepMins'], 'prepMins');
    assertSame(4, $normalized['details']['serves'], 'serves');
});

check('aliases are normalised, not stored blank', function () use ($valid): void {
    $recipe = $valid;
    $recipe['times'] = array('prep' => 20, 'cook' => 45);
    $recipe['details'] = array('servings' => 4, 'calories' => 520);
    $recipe['components'][0]['ingredients'][0] = array(
        'name' => 'Chicken thighs', 'quantity' => 600, 'unit' => 'g', 'note' => 'boneless',
    );
    $normalized = RecipePayload::normalize($recipe);
    assertSame(20, $normalized['times']['prepMins'], 'prep alias');
    assertSame(45, $normalized['times']['cookMins'], 'cook alias');
    assertSame(4, $normalized['details']['serves'], 'servings alias');
    assertSame(520, $normalized['details']['cals'], 'calories alias');
    assertSame('600', $normalized['components'][0]['ingredients'][0]['amount'], 'quantity alias');
    assertSame('g', $normalized['components'][0]['ingredients'][0]['denom'], 'unit alias');
});

check('empty components are rejected', function () use ($valid): void {
    $recipe = $valid;
    $recipe['components'] = array();
    assertRejected($recipe, 'components');
});

check('missing components are rejected on create', function () use ($valid): void {
    $recipe = $valid;
    unset($recipe['components']);
    assertRejected($recipe, 'components');
});

check('component without ingredients is rejected', function () use ($valid): void {
    $recipe = $valid;
    $recipe['components'] = array(array('title' => 'Main', 'ingredients' => array()));
    assertRejected($recipe, 'ingredients');
});

check('ingredient without title is rejected', function () use ($valid): void {
    $recipe = $valid;
    $recipe['components'][0]['ingredients'][0] = array('amount' => '600', 'denom' => 'g', 'extra' => '');
    assertRejected($recipe, 'title');
});

check('plain-string ingredient is rejected with guidance', function () use ($valid): void {
    $recipe = $valid;
    $recipe['components'][0]['ingredients'] = array('600 g chicken thighs');
    assertRejected($recipe, 'must be an object');
});

check('empty steps are rejected', function () use ($valid): void {
    $recipe = $valid;
    $recipe['steps'] = array();
    assertRejected($recipe, 'steps');
});

check('non-string step is rejected', function () use ($valid): void {
    $recipe = $valid;
    $recipe['steps'] = array(array('text' => 'Season the chicken.'));
    assertRejected($recipe, 'steps[0]');
});

check('unknown recipe field is rejected', function () use ($valid): void {
    $recipe = $valid;
    $recipe['ingredients'] = array('Chicken');
    assertRejected($recipe, 'Unsupported recipe field');
});

check('unknown times key is rejected with allowed keys', function () use ($valid): void {
    $recipe = $valid;
    $recipe['times'] = array('restMins' => 10);
    assertRejected($recipe, 'prepMins');
});

check('unknown details key is rejected with serves hint', function () use ($valid): void {
    $recipe = $valid;
    $recipe['details'] = array('portion_count' => 4);
    assertRejected($recipe, 'serves');
});

check('unknown taxonomy is rejected', function () use ($valid): void {
    $recipe = $valid;
    $recipe['taxonomies'] = array('course' => array('main'));
    assertRejected($recipe, 'mealtime');
});

check('nutrition length mismatch is rejected', function () use ($valid): void {
    $recipe = $valid;
    $recipe['nutrition_titles'] = array('Protein', 'Fat');
    $recipe['nutrition_amounts'] = array('42 g');
    assertRejected($recipe, 'same number');
});

check('partial update may omit components and steps', function (): void {
    $normalized = RecipePayload::normalize(array('details' => array('servings' => 4)), true);
    assertSame(4, $normalized['details']['serves'], 'partial serves');
    assertSame(false, array_key_exists('components', $normalized), 'components omitted');
});

check('partial update still rejects empty components when supplied', function (): void {
    assertRejected(array('components' => array()), 'components', true);
});

check('negative time is rejected', function () use ($valid): void {
    $recipe = $valid;
    $recipe['times'] = array('prepMins' => -5);
    assertRejected($recipe, 'non-negative');
});

// 1x1 transparent PNG.
$pngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=';

check('valid PNG upload is accepted and filename sanitised', function () use ($pngBase64): void {
    $result = RecipePayload::validateImageUpload($pngBase64, 'My Dish Photo!.png');
    assertSame('image/png', $result['mime_type'], 'mime');
    assertSame('My-Dish-Photo.png', $result['filename'], 'filename');
});

check('data URI prefix is accepted', function () use ($pngBase64): void {
    $result = RecipePayload::validateImageUpload('data:image/png;base64,' . $pngBase64, 'dish.png');
    assertSame('image/png', $result['mime_type'], 'mime');
});

check('missing extension is added from detected mime', function () use ($pngBase64): void {
    $result = RecipePayload::validateImageUpload($pngBase64, 'dish');
    assertSame('dish.png', $result['filename'], 'filename');
});

check('empty image data is rejected', function (): void {
    try {
        RecipePayload::validateImageUpload('', 'dish.png');
    } catch (InvalidArgumentException $exception) {
        if (!str_contains($exception->getMessage(), 'data_base64')) {
            throw new RuntimeException('wrong message: ' . $exception->getMessage());
        }
        return;
    }
    throw new RuntimeException('empty data was accepted');
});

check('non-image data is rejected', function (): void {
    try {
        RecipePayload::validateImageUpload(base64_encode('this is not an image at all'), 'dish.png');
    } catch (InvalidArgumentException $exception) {
        if (!str_contains($exception->getMessage(), 'Only JPEG, PNG, WebP or GIF')) {
            throw new RuntimeException('wrong message: ' . $exception->getMessage());
        }
        return;
    }
    throw new RuntimeException('non-image data was accepted');
});

check('extension mismatch is rejected', function () use ($pngBase64): void {
    try {
        RecipePayload::validateImageUpload($pngBase64, 'dish.jpg');
    } catch (InvalidArgumentException $exception) {
        if (!str_contains($exception->getMessage(), 'does not match')) {
            throw new RuntimeException('wrong message: ' . $exception->getMessage());
        }
        return;
    }
    throw new RuntimeException('mismatched extension was accepted');
});

check('oversize image is rejected before decoding', function (): void {
    try {
        RecipePayload::validateImageUpload(str_repeat('A', 14000000), 'huge.jpg');
    } catch (InvalidArgumentException $exception) {
        if (!str_contains($exception->getMessage(), 'too large')) {
            throw new RuntimeException('wrong message: ' . $exception->getMessage());
        }
        return;
    }
    throw new RuntimeException('oversize data was accepted');
});

check('invalid base64 is rejected', function (): void {
    try {
        RecipePayload::validateImageUpload('not!!base64@@', 'dish.png');
    } catch (InvalidArgumentException $exception) {
        if (!str_contains($exception->getMessage(), 'base64')) {
            throw new RuntimeException('wrong message: ' . $exception->getMessage());
        }
        return;
    }
    throw new RuntimeException('invalid base64 was accepted');
});

if ($failures) {
    fwrite(STDERR, "FAILED (" . count($failures) . " of {$checks} checks):\n");
    foreach ($failures as $failure) {
        fwrite(STDERR, ' - ' . $failure . "\n");
    }
    exit(1);
}

echo "OK ({$checks} checks)\n";
