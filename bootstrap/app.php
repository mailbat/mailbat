<?php

use App\Actions\NotifyAdminsOfFailure;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\RequireSetup;
use App\Http\Middleware\SetUserLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Until the first-run setup is done, every page leads to the setup wizard; users see the language they chose.
        $middleware->web(append: [RequireSetup::class, SetUserLocale::class]);

        $middleware->alias(['api.token' => AuthenticateApiToken::class]);

        $middleware->encryptCookies(except: [
            'sidebar_desktop_open',
        ]);

        // Mail clients send the one-click unsubscribe POST without a CSRF token; the signed link protects it.
        // The embedded subscription forms post from other websites, which have no CSRF token either; the honeypot
        // and the rate limit protect them. The mail providers' bounce notifications carry a secret token instead.
        $middleware->preventRequestForgery(except: [
            'unsubscribe/*',
            'subscribe/*',
            'webhooks/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every reported (unhandled) exception also alerts the super admins, at most once an hour.
        $exceptions->report(fn (Throwable $exception) => app(NotifyAdminsOfFailure::class)($exception));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
