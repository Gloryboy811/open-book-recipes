<?php
/**
 * Copy this file to config.php and fill in the credentials.
 * Keep config.php outside the public web root. Never commit real credentials.
 *
 * OAuth is provided by Auth0 (or another compatible OAuth 2.1 / OIDC provider).
 * The issuer must exactly match the provider's "iss" claim, including trailing slash.
 * The audience must exactly match the API identifier and MCP resource URI.
 */
return array(
    'mcp_host' => 'mcp.example.com',
    'oauth_issuer' => 'https://YOUR-TENANT.eu.auth0.com/',
    'oauth_audience' => 'https://mcp.example.com',
    'wordpress_api_url' => 'https://example.com/wp-json/open-book-recipes/v1/recipes',
    'wordpress_username' => 'recipe-api-user',
    'wordpress_application_password' => 'xxxx xxxx xxxx xxxx xxxx xxxx',
);
