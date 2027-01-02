<?php

use App\Actions\LookUpDnsRecords;
use App\Enums\Permission;
use App\Enums\SettingField;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;

/**
 * An AI app that identifies itself with a Client ID Metadata Document (as Claude does by default): its client_id is
 * the address of a JSON document it publishes, instead of the id of a registration.
 */
const CIMD_CLIENT_ID = 'https://app.example.com/oauth/client.json';
const CIMD_REDIRECT_URI = 'https://app.example.com/oauth/callback';

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $privateKey);

    config([
        'passport.private_key' => $privateKey,
        'passport.public_key' => openssl_pkey_get_details($key)['key'],
    ]);

    fakeDnsAddresses(['app.example.com' => ['93.184.215.14']]);
});

/**
 * @param  array<string, list<string>>  $addressesByHost
 */
function fakeDnsAddresses(array $addressesByHost): void
{
    app()->instance(LookUpDnsRecords::class, new class($addressesByHost) extends LookUpDnsRecords
    {
        /**
         * @param  array<string, list<string>>  $addressesByHost
         */
        public function __construct(private array $addressesByHost) {}

        public function addresses(string $host): array
        {
            return $this->addressesByHost[$host] ?? [];
        }
    });
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function clientMetadataDocument(array $overrides = []): array
{
    return [
        'client_id' => CIMD_CLIENT_ID,
        'client_name' => 'Example Assistant',
        'redirect_uris' => [CIMD_REDIRECT_URI],
        'token_endpoint_auth_method' => 'none',
        ...$overrides,
    ];
}

/**
 * Open the consent screen as the app would send the user to it.
 *
 * @return array{response: TestResponse, verifier: string}
 */
function authorizeWithMetadataDocument(string $redirectUri = CIMD_REDIRECT_URI): array
{
    $verifier = Str::random(64);

    // Passport keeps the clients it found for the rest of the request; here every request runs in one process.
    Once::flush();

    $response = test()->get(route('passport.authorizations.authorize', [
        'client_id' => CIMD_CLIENT_ID,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state-value',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]));

    return ['response' => $response, 'verifier' => $verifier];
}

test('the oauth metadata tells the apps that they may use a metadata document', function () {
    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('client_id_metadata_document_supported', true)
        ->assertJsonPath('registration_endpoint', route('mcp.oauth.register'));
});

test('an app identified by its metadata document is approved, gets tokens and calls the mcp server', function () {
    Http::fake([CIMD_CLIENT_ID => Http::response(clientMetadataDocument(), 200, ['Cache-Control' => 'max-age=600'])]);
    $this->actingAs(userWithPermissions(Permission::ListsView));

    ['response' => $consentScreen, 'verifier' => $verifier] = authorizeWithMetadataDocument();
    $consentScreen->assertOk()
        ->assertSee('Example Assistant')
        ->assertSee('data-test="client-verified"', false)
        ->assertSee('app.example.com');

    expect(Client::query()->count())->toBe(0);

    $redirect = $this->post(route('passport.authorizations.approve'), ['state' => '', 'auth_token' => session('authToken')])
        ->assertRedirect()->headers->get('Location');
    expect($redirect)->toStartWith(CIMD_REDIRECT_URI);
    parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);

    $client = Client::query()->sole();
    expect($client->name)->toBe('Example Assistant')
        ->and($client->getAttribute('metadata_document_url'))->toBe(CIMD_CLIENT_ID)
        ->and($client->redirect_uris)->toBe([CIMD_REDIRECT_URI]);

    $tokens = $this->postJson(route('passport.token'), [
        'grant_type' => 'authorization_code',
        'client_id' => CIMD_CLIENT_ID,
        'redirect_uri' => CIMD_REDIRECT_URI,
        'code_verifier' => $verifier,
        'code' => $query['code'],
    ])->assertOk()->json();

    $tokens = $this->postJson(route('passport.token'), [
        'grant_type' => 'refresh_token',
        'client_id' => CIMD_CLIENT_ID,
        'refresh_token' => $tokens['refresh_token'],
    ])->assertOk()->json();

    app('auth')->forgetGuards();
    $this->withToken($tokens['access_token'])
        ->postJson(route('mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertOk()
        ->assertJsonFragment(['name' => 'list_mailing_lists']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Accept', 'application/json'));
});

test('an app that registered itself is shown as unverified', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView));
    $clientId = $this->postJson(route('mcp.oauth.register'), ['client_name' => 'Claude', 'redirect_uris' => [CIMD_REDIRECT_URI]])->json('client_id');

    $this->get(route('passport.authorizations.authorize', [
        'client_id' => $clientId,
        'redirect_uri' => CIMD_REDIRECT_URI,
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
    ]))->assertOk()->assertSee('data-test="client-unverified"', false);
});

test('an invalid metadata document is refused', function (array $document) {
    Http::fake([CIMD_CLIENT_ID => Http::response($document)]);
    $this->actingAs(superAdmin());

    authorizeWithMetadataDocument()['response']->assertUnauthorized();

    expect(Client::query()->count())->toBe(0);
})->with([
    'another client_id' => fn () => clientMetadataDocument(['client_id' => 'https://app.example.com/oauth/other.json']),
    'no redirect address' => fn () => clientMetadataDocument(['redirect_uris' => []]),
    'a client secret' => fn () => clientMetadataDocument(['client_secret' => 'secret']),
    'a shared secret method' => fn () => clientMetadataDocument(['token_endpoint_auth_method' => 'client_secret_basic']),
    'a key instead of no authentication' => fn () => clientMetadataDocument(['token_endpoint_auth_method' => null, 'token_endpoint_auth_methods_supported' => ['private_key_jwt']]),
]);

test('the redirect address must be one of the document', function () {
    Http::fake([CIMD_CLIENT_ID => Http::response(clientMetadataDocument())]);
    $this->actingAs(superAdmin());

    authorizeWithMetadataDocument('https://attacker.example.net/callback')['response']->assertUnauthorized();
});

test('the document is not fetched from a private network, through a redirect, or when it is too large', function (string $case) {
    match ($case) {
        'private network' => fakeDnsAddresses(['app.example.com' => ['10.0.0.5']]),
        'redirect' => Http::fake([CIMD_CLIENT_ID => Http::response('', 302, ['Location' => 'https://other.example.com/client.json'])]),
        'too large' => Http::fake([CIMD_CLIENT_ID => Http::response(clientMetadataDocument(['client_name' => str_repeat('a', 6000)]))]),
    };
    Http::preventStrayRequests();
    $this->actingAs(superAdmin());

    authorizeWithMetadataDocument()['response']->assertUnauthorized();

    if ($case === 'private network') {
        Http::assertNothingSent();
    }
})->with(['private network', 'redirect', 'too large']);

test('a client_id that is not the address of a document is not fetched', function (string $clientId) {
    Http::fake();
    $this->actingAs(superAdmin());

    $this->get(route('passport.authorizations.authorize', [
        'client_id' => $clientId,
        'redirect_uri' => CIMD_REDIRECT_URI,
        'response_type' => 'code',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
    ]))->assertUnauthorized();

    Http::assertNothingSent();
})->with([
    'plain http' => 'http://app.example.com/oauth/client.json',
    'no path' => 'https://app.example.com/',
    'a fragment' => 'https://app.example.com/oauth/client.json#x',
    'dot segments' => 'https://app.example.com/oauth/../client.json',
    'this installation' => fn () => rtrim((string) config('app.url'), '/').'/client.json',
    'not an address' => 'example-assistant',
]);

test('restricted, a document whose redirect address is not allowed is refused', function () {
    Setting::setValue(SettingField::McpClients->value, 'restricted');
    Http::fake([CIMD_CLIENT_ID => Http::response(clientMetadataDocument())]);
    $this->actingAs(superAdmin());

    authorizeWithMetadataDocument()['response']->assertUnauthorized();

    Setting::setValue(SettingField::McpRedirectDomains->value, 'https://app.example.com');

    authorizeWithMetadataDocument()['response']->assertOk();
});

test('the document is kept in the cache, and a stored app keeps working while it cannot be fetched', function () {
    Http::fakeSequence(CIMD_CLIENT_ID)
        ->push(clientMetadataDocument(), 200, ['Cache-Control' => 'max-age=600'])
        ->push('', 503)
        ->push(clientMetadataDocument(['client_name' => 'Renamed Assistant']));
    $this->actingAs(superAdmin());

    authorizeWithMetadataDocument()['response']->assertOk();
    $this->post(route('passport.authorizations.approve'), ['state' => '', 'auth_token' => session('authToken')])->assertRedirect();
    authorizeWithMetadataDocument()['response']->assertOk();
    Http::assertSentCount(1);

    $this->travel(11)->minutes();
    authorizeWithMetadataDocument()['response']->assertOk()->assertSee('Example Assistant');
    Http::assertSentCount(2);

    authorizeWithMetadataDocument()['response']->assertOk()->assertSee('Renamed Assistant');
    expect(Client::query()->sole()->name)->toBe('Renamed Assistant');
});
