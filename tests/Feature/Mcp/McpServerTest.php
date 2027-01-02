<?php

use App\Models\User;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;

/**
 * @return array<string, mixed>
 */
function initializeMessage(): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
        ],
    ];
}

test('the mcp server answers a user signed in with an oauth token', function () {
    Passport::actingAs(User::factory()->create(), ['mcp:use']);

    $this->postJson(route('mcp'), initializeMessage())
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Mailbat')
        ->assertJsonPath('result.serverInfo.version', config('app.version'));
});

test('the mcp server sends an unauthenticated client to the oauth metadata', function () {
    $response = $this->postJson(route('mcp'), initializeMessage());

    $response->assertUnauthorized();
    expect($response->headers->get('WWW-Authenticate'))->toContain(route('mcp.oauth.protected-resource'));
});

test('the oauth metadata points the ai apps to the authorization code flow with pkce', function () {
    $this->getJson(route('mcp.oauth.authorization-server'))
        ->assertOk()
        ->assertJsonPath('authorization_endpoint', route('passport.authorizations.authorize'))
        ->assertJsonPath('token_endpoint', route('passport.token'))
        ->assertJsonPath('registration_endpoint', route('mcp.oauth.register'))
        ->assertJsonPath('code_challenge_methods_supported', ['S256']);
});

test('an ai app can register itself as an oauth client', function () {
    $this->postJson(route('mcp.oauth.register'), [
        'client_name' => 'Claude',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
    ])->assertCreated();

    expect(Client::query()->where('name', 'Claude')->exists())->toBeTrue();
});

test('the client registration is rate limited', function () {
    foreach (range(1, 10) as $attempt) {
        $this->postJson(route('mcp.oauth.register'), ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertCreated();
    }

    $this->postJson(route('mcp.oauth.register'), ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])
        ->assertTooManyRequests();
});

test('the oauth metadata is not limited as tightly as the registration', function () {
    foreach (range(1, 20) as $attempt) {
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk();
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk();
    }

    $this->postJson(route('mcp.oauth.register'), ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertCreated();
});

test('browser-based mcp clients may call the server and its oauth endpoints from another origin', function (string $path) {
    $this->call('OPTIONS', $path, server: [
        'HTTP_ORIGIN' => 'http://localhost:6274',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type,mcp-protocol-version',
    ])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', '*');
})->with(['/mcp', '/oauth/register', '/oauth/token', '/.well-known/oauth-authorization-server', '/.well-known/oauth-protected-resource/mcp']);

test('a browser-based mcp client can read where to sign in', function () {
    $this->withHeader('Origin', 'http://localhost:6274')
        ->postJson(route('mcp'), initializeMessage())
        ->assertUnauthorized()
        ->assertHeader('Access-Control-Expose-Headers', 'WWW-Authenticate, Mcp-Session-Id');
});
