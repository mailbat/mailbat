<?php

namespace App\Http\Middleware;

use App\Actions\CheckSetupStatus;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends every visitor to the setup wizard until the first-run setup is completed.
 */
class RequireSetup
{
    public function __construct(private readonly CheckSetupStatus $checkSetupStatus) {}

    public function handle(Request $request, Closure $next): Response
    {
        // The wizard is a Livewire page, so its own requests and assets must get through.
        if ($request->routeIs('setup') || $request->is('livewire*', 'flux*') || ($this->checkSetupStatus)()) {
            return $next($request);
        }

        return redirect()->route('setup');
    }
}
