<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds client_id_metadata_document_supported to the OAuth metadata of the MCP server (built by laravel/mcp), so the AI
 * apps may identify themselves with a Client ID Metadata Document instead of registering (see
 * ResolveClientMetadataDocument).
 */
class AdvertiseClientMetadataDocuments
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response instanceof JsonResponse && $request->routeIs('mcp.oauth.authorization-server', 'mcp.oauth.authorization-server.nested')) {
            $response->setData([...(array) $response->getData(true), 'client_id_metadata_document_supported' => true]);
        }

        return $response;
    }
}
