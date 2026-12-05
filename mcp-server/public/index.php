<?php
/**
 * Streamable HTTP entry point for the Open Book Recipes MCP adapter.
 */

declare(strict_types=1);

use Http\Discovery\Psr17Factory;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
use Mcp\Server\Server;
use Mcp\Server\Session\FileSessionLock;
use Mcp\Server\Session\FileSessionStore;
use Mcp\Server\Transport\Http\Middleware\AuthorizationMiddleware;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\Http\Middleware\ProtectedResourceMetadataMiddleware;
use Mcp\Server\Transport\Http\OAuth\JwtTokenValidator;
use Mcp\Server\Transport\Http\OAuth\ProtectedResourceMetadata;
use Mcp\Server\Transport\Http\OAuth\ScopePolicy;
use Mcp\Server\Transport\StreamableHttpTransport;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

$root = dirname(__DIR__);
$configFile = $root . '/config.php';

if (!is_file($configFile) || !is_readable($configFile)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('error' => 'MCP server is not configured.'));
    exit;
}

$config = require $configFile;
$autoload = $root . '/vendor/autoload.php';

if (!is_array($config) || !is_file($autoload)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('error' => 'MCP server dependencies or configuration are missing.'));
    exit;
}

require $autoload;

$required = array(
    'mcp_host',
    'oauth_issuer',
    'oauth_audience',
    'wordpress_api_url',
    'wordpress_username',
    'wordpress_application_password',
);

foreach ($required as $key) {
    if (empty($config[$key]) || !is_string($config[$key])) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('error' => 'MCP server configuration is incomplete.'));
        exit;
    }
}

$apiUrl = filter_var($config['wordpress_api_url'], FILTER_VALIDATE_URL);
$apiHost = $apiUrl ? parse_url($apiUrl, PHP_URL_HOST) : false;
$issuerUrl = filter_var($config['oauth_issuer'], FILTER_VALIDATE_URL);
$audienceUrl = filter_var($config['oauth_audience'], FILTER_VALIDATE_URL);
$mcpHost = strtolower(trim($config['mcp_host']));

if (
    !$apiUrl ||
    'https' !== strtolower((string) parse_url($apiUrl, PHP_URL_SCHEME)) ||
    !$apiHost ||
    !$issuerUrl ||
    'https' !== strtolower((string) parse_url($issuerUrl, PHP_URL_SCHEME)) ||
    !$audienceUrl ||
    'https' !== strtolower((string) parse_url($audienceUrl, PHP_URL_SCHEME)) ||
    '' === $mcpHost ||
    false !== strpos($mcpHost, '/')
) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('error' => 'MCP and OAuth configuration must use valid HTTPS URLs and a hostname.'));
    exit;
}

$sessionDirectory = $root . '/var/sessions';
$cacheDirectory = $root . '/var/cache/oauth';

foreach (array($sessionDirectory, $cacheDirectory) as $directory) {
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('error' => 'MCP storage directories could not be created.'));
        exit;
    }

    if (!is_writable($directory)) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('error' => 'MCP storage directories are not writable.'));
        exit;
    }
}

$resourceMetadata = new ProtectedResourceMetadata(
    resource: rtrim($config['oauth_audience'], '/'),
    authorizationServers: array($config['oauth_issuer']),
    scopesSupported: array('recipes:create'),
    resourceName: 'Open Book Recipes'
);

$tokenValidator = JwtTokenValidator::fromIssuer(
    issuer: $config['oauth_issuer'],
    audience: rtrim($config['oauth_audience'], '/'),
    cache: new FilesystemAdapter('open_book_recipes_oauth', 3600, $cacheDirectory)
);

$scopePolicy = new ScopePolicy(default: array('recipes:create'));

$server = Server::builder()
    ->setServerInfo('Open Book Recipes', '0.1.0')
    ->setDiscovery($root, array('src'))
    ->setSession(new FileSessionStore($sessionDirectory))
    ->setSessionLock(new FileSessionLock($sessionDirectory))
    ->build();

$transport = new StreamableHttpTransport(
    (new Psr17Factory())->createServerRequestFromGlobals(),
    middleware: array(
        new CorsMiddleware(),
        new DnsRebindingProtectionMiddleware(allowedHosts: array($mcpHost)),
        new ProtectedResourceMetadataMiddleware($resourceMetadata),
        new AuthorizationMiddleware($tokenValidator, $resourceMetadata, $scopePolicy),
    )
);

(new SapiEmitter())->emit($server->run($transport));
