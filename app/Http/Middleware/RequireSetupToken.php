<?php

namespace App\Http\Middleware;

use App\Actions\SetupToken;
use Closure;
use Illuminate\Http\Request;
use Laravel\Head\Facades\Head;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens the setup wizard only for a browser that came with the setup token (see SetupToken). The address with the token
 * unlocks the session and leads on to the wizard without it, so the token does not stay in the address bar or the
 * history; without an unlocked session the page tells how to get the address.
 */
class RequireSetupToken
{
    public function __construct(private readonly SetupToken $setupToken) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->query('token');

        if (is_string($token) && $token !== '' && $this->setupToken->matches($token)) {
            $this->setupToken->unlock();

            return redirect()->route('setup');
        }

        if (! $this->setupToken->isUnlocked()) {
            Head::title(__('setup.locked.title'));

            return response()->view('setup.locked', status: Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
