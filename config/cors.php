<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    // The MCP server and its OAuth endpoints are called from the browser by browser-based MCP clients (e.g. the MCP
    // Inspector). They authenticate with a Bearer token, not with cookies, so any origin may call them.
    'paths' => [
        'api/*',
        'sanctum/csrf-cookie',
        'mcp',
        'oauth/register',
        'oauth/token',
        'oauth/token/refresh',
        '.well-known/oauth-protected-resource',
        '.well-known/oauth-protected-resource/*',
        '.well-known/oauth-authorization-server',
        '.well-known/oauth-authorization-server/*',
    ],

    'allowed_methods' => ['*'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    // The MCP clients read where to sign in from WWW-Authenticate, and keep their session with Mcp-Session-Id.
    'exposed_headers' => ['WWW-Authenticate', 'Mcp-Session-Id'],

    'max_age' => 0,

    'supports_credentials' => false,

];
