<?php

namespace App\Actions;

use App\Models\Setting;
use App\Models\Webhook;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;

/**
 * The OAuth clients of the AI apps that identify themselves with a Client ID Metadata Document (CIMD,
 * draft-ietf-oauth-client-id-metadata-document) instead of registering themselves: their client_id is an https
 * address, and the JSON document at that address, published by the app, gives its name and redirect addresses.
 *
 * Passport calls it (see Passport::resolveClientsUsing()) for every client_id that is not the UUID of a stored client,
 * with the client it stored for the address before, if any. The first time it returns an unsaved client, which
 * Passport stores when the user approves it; later it keeps the stored client up to date with the document.
 *
 * The document is fetched from a public address only (the address the host points to is checked and used for the
 * call, as with the webhooks), without following redirects, with at most 5 KB of it downloaded, and kept in the cache as long as
 * its Cache-Control allows, between 5 minutes and a day.
 */
class ResolveClientMetadataDocument
{
    public const int MAX_BYTES = 5120;

    public const int TIMEOUT_SECONDS = 5;

    public const int MIN_CACHE_SECONDS = 300;

    public const int MAX_CACHE_SECONDS = 86400;

    public const int DEFAULT_CACHE_SECONDS = 3600;

    /**
     * How many documents one address (IP) may make the server fetch in a minute.
     */
    public const int FETCHES_PER_MINUTE = 20;

    public const int MAX_REDIRECT_URIS = 10;

    /**
     * The client for the client_id, or null when it is not a usable client: not a metadata document address, the
     * document is invalid, or its redirect addresses are not allowed under System settings → AI apps. When the
     * document cannot be fetched for now (network error, server error), the stored client is kept.
     */
    public function __invoke(string $clientId, ?Client $stored): ?Client
    {
        if (! self::isClientIdUrl($clientId)) {
            return null;
        }

        $document = $this->document($clientId);

        if ($document === false) {
            return null;
        }

        if (is_null($document)) {
            return $stored;
        }

        foreach ($document['redirect_uris'] as $redirectUri) {
            if (! self::allowsRedirectUri($redirectUri)) {
                return null;
            }
        }

        $attributes = [
            'name' => $document['client_name'],
            'redirect_uris' => $document['redirect_uris'],
            'metadata_document_url' => $clientId,
        ];

        if ($stored) {
            $stored->forceFill($attributes);

            if ($stored->isDirty()) {
                $stored->save();
            }

            return $stored;
        }

        return Passport::client()->forceFill($attributes);
    }

    /**
     * Whether the client_id is the address of a metadata document: an https address with a path, without user,
     * password, fragment or dot segments, that is not this installation itself. It is compared as written, never
     * normalized.
     */
    public static function isClientIdUrl(string $clientId): bool
    {
        if (strlen($clientId) > 2048 || ! str_starts_with($clientId, 'https://') || str_contains($clientId, '#')) {
            return false;
        }

        $parts = parse_url($clientId);

        if ($parts === false || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $path = $parts['path'] ?? '';

        if ($path === '' || $path === '/' || preg_match('~(^|/)\.\.?(/|$)~', $path) === 1) {
            return false;
        }

        if (strtolower($parts['host']) === strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST))) {
            return false;
        }

        return Webhook::isUrlAllowed($clientId);
    }

    /**
     * Whether a redirect address of a document may be used, under System settings → AI apps: the same rule as the
     * client registration of laravel/mcp applies to the apps that registered themselves.
     */
    public static function allowsRedirectUri(string $redirectUri): bool
    {
        $allowedDomains = Setting::mcpRedirectDomains();

        if (in_array('*', $allowedDomains, true)) {
            return true;
        }

        if (! in_array(parse_url($redirectUri, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return true;
        }

        $parts = parse_url($redirectUri);
        $isLocalhostUrl = ($parts['scheme'] ?? null) === 'http' && ! isset($parts['user']) && ! isset($parts['pass'])
            && in_array($parts['host'] ?? null, ['localhost', '127.0.0.1', '[::1]'], true);

        foreach ($allowedDomains as $domain) {
            if ($isLocalhostUrl && in_array(rtrim(Str::after($domain, '://'), '/'), ['localhost', '127.0.0.1', '[::1]'], true)) {
                return true;
            }

            if (str_starts_with($redirectUri, rtrim($domain, '/').'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The checked document from the cache, or fetched: false when it is invalid, null when it cannot be fetched now.
     *
     * @return array{client_name: string, redirect_uris: list<string>}|false|null
     */
    protected function document(string $url): array|false|null
    {
        $cacheKey = 'oauth-client-metadata:'.sha1($url);

        /** @var array{client_name: string, redirect_uris: list<string>}|null $cached */
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        if (RateLimiter::tooManyAttempts($rateLimitKey = 'oauth-client-metadata:'.request()->ip(), self::FETCHES_PER_MINUTE)) {
            return null;
        }

        RateLimiter::hit($rateLimitKey);

        $response = $this->fetch($url);

        if (! $response instanceof Response) {
            return $response;
        }

        $document = $this->validDocument($url, $response);

        if (is_array($document)) {
            Cache::put($cacheKey, $document, $this->cacheSeconds($response));
        }

        return $document;
    }

    /**
     * The answer of the document's address: false when it may not be called or answered with an error of the client,
     * null when it could not be reached or answered with an error of the server.
     */
    protected function fetch(string $url): Response|false|null
    {
        $options = [];

        if (! app()->isLocal()) {
            $address = Webhook::resolveAddress($url);

            if ($address === false) {
                return false;
            }

            if (is_null($address)) {
                return null;
            }

            $options['curl'] = [CURLOPT_RESOLVE => [Webhook::pinnedResolveEntry($url, $address)]];
        }

        $isTooLarge = false;

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::TIMEOUT_SECONDS)
                ->withOptions([
                    ...$options,
                    // Stops the download as soon as it is larger than the limit, with or without a Content-Length.
                    'progress' => function (int $downloadTotal, int $downloaded) use (&$isTooLarge): void {
                        if ($downloadTotal > self::MAX_BYTES || $downloaded > self::MAX_BYTES) {
                            $isTooLarge = true;

                            throw new \LengthException('The client metadata document is too large.');
                        }
                    },
                ])
                ->withoutRedirecting()
                ->withUserAgent(config('app.name').' OAuth')
                ->accept('application/json')
                ->get($url);
        } catch (ConnectionException) {
            return $isTooLarge ? false : null;
        }

        if ($response->serverError() || $response->status() === 429) {
            return null;
        }

        return $response->status() === 200 ? $response : false;
    }

    /**
     * The name and redirect addresses of the document, or false when it is not a valid document of a public client
     * for this address.
     *
     * @return array{client_name: string, redirect_uris: list<string>}|false
     */
    protected function validDocument(string $url, Response $response): array|false
    {
        $content = $response->body();

        if (strlen($content) > self::MAX_BYTES) {
            return false;
        }

        $document = json_decode($content, true);

        if (! is_array($document) || array_is_list($document) || ($document['client_id'] ?? null) !== $url) {
            return false;
        }

        if (array_key_exists('client_secret', $document) || array_key_exists('client_secret_expires_at', $document)) {
            return false;
        }

        if (! $this->isPublicClient($document)) {
            return false;
        }

        $redirectUris = $document['redirect_uris'] ?? null;

        if (! is_array($redirectUris) || ! array_is_list($redirectUris) || $redirectUris === [] || count($redirectUris) > self::MAX_REDIRECT_URIS) {
            return false;
        }

        foreach ($redirectUris as $redirectUri) {
            if (! is_string($redirectUri) || strlen($redirectUri) > 1024 || ! $this->isRedirectUri($redirectUri)) {
                return false;
            }
        }

        $name = $document['client_name'] ?? null;

        if (! is_null($name) && ! is_string($name)) {
            return false;
        }

        $name = Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $name)), 255, '');

        return [
            'client_name' => $name !== '' ? $name : (string) parse_url($url, PHP_URL_HOST),
            'redirect_uris' => array_values(array_unique($redirectUris)),
        ];
    }

    /**
     * Whether the document describes a public client (token_endpoint_auth_method "none", the default of a metadata
     * document): the clients that authenticate with a key (private_key_jwt) are not supported, and a shared secret
     * may not be used with a metadata document at all.
     *
     * @param  array<string, mixed>  $document
     */
    protected function isPublicClient(array $document): bool
    {
        if (array_key_exists('token_endpoint_auth_methods_supported', $document)) {
            $methods = $document['token_endpoint_auth_methods_supported'];

            if (! is_array($methods) || ! in_array('none', $methods, true)) {
                return false;
            }

            foreach ($methods as $method) {
                if (is_string($method) && str_starts_with($method, 'client_secret')) {
                    return false;
                }
            }
        }

        return ! array_key_exists('token_endpoint_auth_method', $document) || $document['token_endpoint_auth_method'] === 'none';
    }

    /**
     * Whether the redirect address is an http(s) address, or one of a custom scheme allowed for desktop apps
     * (mcp.custom_schemes, e.g. cursor://).
     */
    protected function isRedirectUri(string $redirectUri): bool
    {
        $scheme = parse_url($redirectUri, PHP_URL_SCHEME);

        if (in_array($scheme, ['http', 'https'], true)) {
            return Str::isUrl($redirectUri, ['http', 'https']) && ! str_contains($redirectUri, '#');
        }

        $host = parse_url($redirectUri, PHP_URL_HOST);

        return in_array($scheme, config('mcp.custom_schemes', []), true) && is_string($host) && $host !== '';
    }

    /**
     * How long the document may be kept: the max-age of its Cache-Control, between 5 minutes and a day.
     */
    protected function cacheSeconds(Response $response): int
    {
        $cacheControl = strtolower($response->header('Cache-Control'));

        if (str_contains($cacheControl, 'no-store') || str_contains($cacheControl, 'no-cache')) {
            return self::MIN_CACHE_SECONDS;
        }

        if (preg_match('/max-age=(\d+)/', $cacheControl, $matches) === 1) {
            return max(self::MIN_CACHE_SECONDS, min(self::MAX_CACHE_SECONDS, (int) $matches[1]));
        }

        return self::DEFAULT_CACHE_SECONDS;
    }
}
