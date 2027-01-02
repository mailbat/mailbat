<?php

use App\Actions\ConnectedAiApps;
use App\Enums\Permission;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * The whole flow an AI app goes through, as Claude and ChatGPT do it: it registers itself, the user approves it on the
 * consent screen, it exchanges the code (with PKCE) for tokens and calls the MCP server with the access token.
 */
beforeEach(function () {
    // Keys of their own, so the test does not need the keys in storage (they are not in the repository).
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $privateKey);

    config([
        'passport.private_key' => $privateKey,
        'passport.public_key' => openssl_pkey_get_details($key)['key'],
    ]);
});

/**
 * Register an app, let the user approve it, and exchange the code for the token response.
 *
 * @return array{client_id: string, access_token: string, refresh_token: string}
 */
function connectAiApp(string $redirectUri = 'https://claude.ai/api/mcp/auth_callback'): array
{
    $clientId = test()->postJson(route('mcp.oauth.register'), ['client_name' => 'Claude', 'redirect_uris' => [$redirectUri]])
        ->assertCreated()
        ->json('client_id');

    $verifier = Str::random(64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    test()->get(route('passport.authorizations.authorize', [
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state-value',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ]))->assertOk()->assertSee(__('mcp.authorize.approve'));

    $redirect = test()->post(route('passport.authorizations.approve'), [
        'state' => '',
        'client_id' => $clientId,
        'auth_token' => session('authToken'),
    ])->assertRedirect()->headers->get('Location');

    expect($redirect)->toStartWith($redirectUri);
    parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
    expect($query['state'])->toBe('state-value');

    $tokens = test()->postJson(route('passport.token'), [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
        'code' => $query['code'],
    ])->assertOk()->json();

    return ['client_id' => $clientId, 'access_token' => $tokens['access_token'], 'refresh_token' => $tokens['refresh_token']];
}

/**
 * Call the MCP server as the app, with only the access token (no session of the user).
 */
function callMcpServer(string $accessToken, string $method = 'tools/list'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($accessToken)->postJson(route('mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method]);
}

test('an approved ai app calls the mcp server with the tools of the user', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView));

    $app = connectAiApp();

    expect(array_column(callMcpServer($app['access_token'])->assertOk()->json('result.tools'), 'name'))->toBe(['list_mailing_lists']);
});

test('the ai app gets a new access token with its refresh token', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView));
    $app = connectAiApp();

    $refreshed = $this->postJson(route('passport.token'), [
        'grant_type' => 'refresh_token',
        'client_id' => $app['client_id'],
        'refresh_token' => $app['refresh_token'],
    ])->assertOk()->json();

    callMcpServer($refreshed['access_token'])->assertOk();
});

test('an ai app the user revoked is refused', function () {
    $this->actingAs($user = userWithPermissions(Permission::ListsView));
    $app = connectAiApp();

    app(ConnectedAiApps::class)->revoke($user, $app['client_id']);

    callMcpServer($app['access_token'])->assertUnauthorized();
    $this->postJson(route('passport.token'), [
        'grant_type' => 'refresh_token',
        'client_id' => $app['client_id'],
        'refresh_token' => $app['refresh_token'],
    ])->assertStatus(400);
});

test('an ai app the user refused gets no code', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView));
    $clientId = $this->postJson(route('mcp.oauth.register'), ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->json('client_id');

    $this->get(route('passport.authorizations.authorize', [
        'client_id' => $clientId,
        'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]))->assertOk();

    $redirect = $this->delete(route('passport.authorizations.deny'), ['state' => '', 'client_id' => $clientId, 'auth_token' => session('authToken')])
        ->assertRedirect()->headers->get('Location');

    expect($redirect)->toContain('error=access_denied')->not->toContain('code=');
});
