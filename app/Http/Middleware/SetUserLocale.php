<?php

namespace App\Http\Middleware;

use App\Enums\Locale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shows the interface in the language the signed-in user chose in their profile settings. Visitors, and users who
 * have not chosen one, get the application's default language.
 */
class SetUserLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = Locale::tryFrom((string) $request->user()?->locale);

        if ($locale) {
            app()->setLocale($locale->value);
        }

        return $next($request);
    }
}
