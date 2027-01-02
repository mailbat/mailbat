<?php

use App\Http\Middleware\AdvertiseClientMetadataDocuments;
use App\Http\Middleware\ApplyMcpClientRestriction;
use App\Mcp\Servers\MailbatServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
|--------------------------------------------------------------------------
| MCP server
|--------------------------------------------------------------------------
|
| The AI apps (Claude, ChatGPT) connect to /mcp. They find the OAuth server in the .well-known metadata, register
| themselves as a client (or identify themselves with a Client ID Metadata Document, see ResolveClientMetadataDocument), and the user approves them on the consent screen (resources/views/mcp/authorize.blade.php).
| Every registration creates an OAuth client, so the public routes are rate limited. Which redirect addresses a new
| client may have is set under System settings → AI apps (ApplyMcpClientRestriction).
|
*/

Route::middleware(['throttle:10,1', ApplyMcpClientRestriction::class, AdvertiseClientMetadataDocuments::class])->group(function () {
    Mcp::oauthRoutes();
});

Mcp::web('/mcp', MailbatServer::class)
    ->middleware(['auth:api', 'throttle:api'])
    ->name('mcp');
