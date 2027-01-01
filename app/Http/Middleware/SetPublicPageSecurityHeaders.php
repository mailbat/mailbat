<?php

namespace App\Http\Middleware;

use App\Models\SubscriptionForm;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * The security headers of the public pages (subscription form, unsubscribe, confirmation, preferences, invitation): a
 * Content Security Policy, no framing and no referrer.
 *
 * Scripts run only from the application itself or with the nonce of the request, which the Vite, Livewire and Flux tags
 * carry. Alpine and Livewire evaluate their expressions with eval, and the components set inline styles, so these two
 * are allowed. While the Vite dev server runs, its address is allowed too.
 *
 * None of the pages may be framed: the embedded subscription form is HTML pasted into another website and posts to the
 * application, so it needs no frame. The referrer is not sent, as the addresses of the pages carry signatures and
 * subscriber identifiers.
 */
class SetPublicPageSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        Vite::useCspNonce();

        $response = $next($request);

        $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy($request));
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function contentSecurityPolicy(Request $request): string
    {
        $devServer = $this->devServerOrigin();
        $devServerSocket = $devServer ? preg_replace('/^http/', 'ws', $devServer) : null;

        $directives = [
            'default-src' => ["'self'"],
            'script-src' => ["'self'", "'nonce-".Vite::cspNonce()."'", "'unsafe-eval'", $devServer],
            'style-src' => ["'self'", "'unsafe-inline'", $devServer],
            'img-src' => ["'self'", 'data:', $devServer],
            'font-src' => ["'self'", 'data:', $devServer],
            'connect-src' => ["'self'", $devServer, $devServerSocket],
            'form-action' => ["'self'", $this->redirectOriginOf($request)],
            'base-uri' => ["'self'"],
            'object-src' => ["'none'"],
            'frame-ancestors' => ["'none'"],
        ];

        return collect($directives)
            ->map(fn (array $sources, string $directive): string => $directive.' '.implode(' ', array_filter($sources)))
            ->implode('; ');
    }

    /**
     * The origin of the address a subscription form sends its visitors to after subscribing. Browsers check the
     * redirect that follows a form submission against form-action, so it is allowed on the page of the form.
     */
    private function redirectOriginOf(Request $request): ?string
    {
        $subscriptionForm = $request->route('subscriptionForm');

        if (! $subscriptionForm instanceof SubscriptionForm || ! $subscriptionForm->redirectsAway()) {
            return null;
        }

        return $this->originOf($subscriptionForm->redirect_url);
    }

    /**
     * The origin of the Vite dev server, while it runs.
     */
    private function devServerOrigin(): ?string
    {
        if (! Vite::isRunningHot()) {
            return null;
        }

        return $this->originOf(trim((string) file_get_contents(Vite::hotFile())));
    }

    /**
     * The scheme, host and port of an address, as a CSP source.
     */
    private function originOf(string $address): ?string
    {
        $url = parse_url($address);

        if (! isset($url['scheme'], $url['host'])) {
            return null;
        }

        return $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
    }
}
