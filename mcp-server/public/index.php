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
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;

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
    'mcp_bearer_token',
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
$mcpHost = strtolower(trim($config['mcp_host']));

if (
    !$apiUrl ||
    'https' !== strtolower((string) parse_url($apiUrl, PHP_URL_SCHEME)) ||
    !$apiHost ||
    '' === $mcpHost ||
    false !== strpos($mcpHost, '/')
) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('error' => 'MCP server URLs must be valid HTTPS URLs and hosts.'));
    exit;
}

$headers = function_exists('getallheaders') ? getallheaders() : array();
$authorization = '';

foreach ($headers as $name => $value) {
    if (0 === strcasecmp($name, 'Authorization')) {
        $authorization = trim((string) $value);
        break;
    }
}

if ('' === $authorization && isset($_SERVER['HTTP_AUTHORIZATION'])) {
    $authorization = trim((string) $_SERVER['HTTP_AUTHORIZATION']);
}

$expectedAuthorization = 'Bearer ' . $config['mcp_bearer_token'];

if (!hash_equals($expectedAuthorization, $authorization)) {
    http_response_code(401);
    header('WWW-Authenticate: Bearer');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('error' => 'A valid MCP bearer token is required.'));
    exit;
}

$sessionDirectory = $root . '/var/sessions';

if (!is_dir($sessionDirectory) && !@mkdir($sessionDirectory, 0700, true) && !is_dir($sessionDirectory)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('error' => 'MCP session storage is unavailable.'));
    exit;
}

if (!is_writable($sessionDirectory)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('error' => 'MCP session storage is not writable.'));
    exit;
}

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
    )
);

(new SapiEmitter())->emit($server->run($transport));
