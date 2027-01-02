<?php

use App\Mcp\Servers\MailbatServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
|--------------------------------------------------------------------------
| MCP server
|--------------------------------------------------------------------------
|
| The AI apps (Claude, ChatGPT) connect to /mcp. They find the OAuth server in the .well-known metadata, register
| themselves as a client, and the user approves them on the consent screen (resources/views/mcp/authorize.blade.php).
| Every registration creates an OAuth client, so the public routes are rate limited.
|
*/

Route::middleware('throttle:10,1')->group(function () {
    Mcp::oauthRoutes();
});

Mcp::web('/mcp', MailbatServer::class)
    ->middleware(['auth:api', 'throttle:api'])
    ->name('mcp');
