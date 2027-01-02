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
| Every registration creates an OAuth client, so it is rate limited more tightly than the metadata. Which redirect addresses a new
| client may have is set under System settings → AI apps (ApplyMcpClientRestriction).
|
*/

Route::middleware(['throttle:mcp-oauth', ApplyMcpClientRestriction::class, AdvertiseClientMetadataDocuments::class])->group(function () {
    Mcp::oauthRoutes();
});

// laravel/mcp names its routes after adding them, so the name lookup is refreshed first.
Route::getRoutes()->refreshNameLookups();
Route::getRoutes()->getByName('mcp.oauth.register')?->middleware('throttle:mcp-registration');

Mcp::web('/mcp', MailbatServer::class)
    ->middleware(['auth:api', 'throttle:api'])
    ->name('mcp');
