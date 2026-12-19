<?php

declare(strict_types=1);

/**
 * Print the inputSchema the MCP SDK generates for each RecipeTools tool,
 * exactly as tools/list will advertise it. Requires composer install first:
 *
 *     composer install
 *     php tests/print-tool-schemas.php
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use Mcp\Server\Capability\Discovery\DocBlockParser;
use Mcp\Server\Capability\Discovery\SchemaGenerator;

$generator = new SchemaGenerator(new DocBlockParser());
$schemas = array();
foreach (array('createRecipe', 'updateRecipe', 'uploadImage', 'getRecipe', 'listRecipes') as $method) {
    $schemas[$method] = $generator->generate(new ReflectionMethod(RecipeTools::class, $method));
}

echo json_encode($schemas, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
