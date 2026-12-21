<?php

namespace App\Http\Middleware;

use App\Actions\CheckSetupStatus;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hides the setup wizard once the first-run setup is completed.
 */
class BlockCompletedSetup
{
    public function __construct(private readonly CheckSetupStatus $checkSetupStatus) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_if(($this->checkSetupStatus)(), 404);

        return $next($request);
    }
}
