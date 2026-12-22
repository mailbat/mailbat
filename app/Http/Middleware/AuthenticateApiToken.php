<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through to the API when it carries a valid API token ("Authorization: Bearer ...") that has the ability
 * the route needs: api.token:subscribers:write. The token is stored on the request as the "api_token" attribute.
 */
class AuthenticateApiToken
{
    /**
     * The token is written to last_used_at at most this often, so a busy integration does not update the row on every call.
     */
    private const int LAST_USED_RESOLUTION_MINUTES = 5;

    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $plainText = $request->bearerToken();
        $token = $plainText ? ApiToken::findByPlainText($plainText) : null;

        if (is_null($token) || $token->isExpired()) {
            return response()->json(['message' => __('api_tokens.errors.unauthenticated')], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        if (! $token->can($ability)) {
            return response()->json(['message' => __('api_tokens.errors.forbidden', ['ability' => $ability])], 403);
        }

        if (is_null($token->last_used_at) || $token->last_used_at->diffInMinutes(now(), true) >= self::LAST_USED_RESOLUTION_MINUTES) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set('api_token', $token);

        return $next($request);
    }
}
