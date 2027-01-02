<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the AI apps tab of the system settings to the client registration of the MCP server: the registration
 * controller of laravel/mcp only accepts the redirect addresses that start with one of mcp.redirect_domains.
 */
class ApplyMcpClientRestriction
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        config(['mcp.redirect_domains' => Setting::mcpRedirectDomains()]);

        return $next($request);
    }
}
