<?php

declare(strict_types=1);

use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

/**
 * MCP tools that delegate all recipe persistence to the WordPress REST API.
 */
final class RecipeTools
{
    /**
     * Create a recipe in WordPress.
     *
     * Pass recipe_json as a JSON object matching the "recipe" field documented
     * in docs/recipe-rest-api.md. Components, steps, times, details, nutrition,
     * image attachment IDs and taxonomy term IDs/slugs use that same schema.
     *
     * New recipes are drafts by default. Only request "publish" when the
     * connected WordPress account has permission to publish recipes.
     *
     * @throws ToolCallException When the recipe payload or WordPress request fails.
     */
    #[McpTool(
        name: 'create_recipe',
        title: 'Create a recipe',
        description: 'Create a recipe in the connected Open Book Recipes WordPress site. Provide recipe_json as a JSON object using the recipe schema in the Open Book Recipes REST API guide. New recipes default to draft. Publishing requires the connected WordPress account to have publish permission. Existing image attachment IDs and existing mealtime/cuisine term IDs or slugs may be supplied in recipe_json.',
        meta: array('securitySchemes' => array(array('type' => 'oauth2', 'scopes' => array('recipes:create'))))
    )]
    public function createRecipe(
        string $title,
        string $recipe_json,
        string $status = 'draft',
        string $content = '',
        string $excerpt = ''
    ): array {
        $title = trim($title);

        if ('' === $title) {
            throw new ToolCallException('A recipe title is required.');
        }

        if (!in_array($status, array('draft', 'pending', 'publish'), true)) {
            throw new ToolCallException('Status must be draft, pending or publish.');
        }

        try {
            $decodedObject = json_decode($recipe_json, false, 512, JSON_THROW_ON_ERROR);
            $recipe = json_decode($recipe_json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ToolCallException('recipe_json must contain valid JSON.');
        }

        if (!is_object($decodedObject) || !is_array($recipe)) {
            throw new ToolCallException('recipe_json must be a JSON object, not an array or scalar.');
        }

        $config = $this->getConfig();
        $payload = array(
            'title' => $title,
            'content' => $content,
            'excerpt' => $excerpt,
            'status' => $status,
            'recipe' => $recipe,
        );

        $context = stream_context_create(array(
            'http' => array(
                'method' => 'POST',
                'header' => implode("\r\n", array(
                    'Authorization: Basic ' . base64_encode(
                        $config['wordpress_username'] . ':' . $config['wordpress_application_password']
                    ),
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'Connection: close',
                )),
                'content' => json_encode($payload, JSON_THROW_ON_ERROR),
                'timeout' => 20,
                'ignore_errors' => true,
                'follow_location' => 0,
                'protocol_version' => 1.1,
            ),
        ));

        $responseBody = @file_get_contents($config['wordpress_api_url'], false, $context);
        $responseHeaders = isset($http_response_header) ? $http_response_header : array();
        $statusCode = 0;

        foreach ($responseHeaders as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches)) {
                $statusCode = (int) $matches[1];
            }
        }

        if (false === $responseBody || $statusCode < 200 || $statusCode >= 300) {
            $message = 'WordPress recipe creation failed (HTTP ' . $statusCode . ').';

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

        if (!is_array($result) || empty($result['id'])) {
            throw new ToolCallException('WordPress returned an unexpected recipe response.');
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
