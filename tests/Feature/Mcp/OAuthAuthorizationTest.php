<?php

use App\Models\User;
use Laravel\Passport\Client;

/**
 * @return array<string, string>
 */
function authorizationQuery(Client $client): array
{
    return [
        'client_id' => $client->id,
        'redirect_uri' => $client->redirect_uris[0],
        'response_type' => 'code',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'state' => 'state-value',
    ];
}

test('the consent screen of an ai app is shown to the signed-in user', function () {
    $user = User::factory()->create();
    $client = Client::factory()->asPublic()->create(['name' => 'Claude']);

    $response = $this->actingAs($user)->get(route('passport.authorizations.authorize', authorizationQuery($client)));

    $response->assertOk()
        ->assertSee('<title>'.__('mcp.authorize.title', ['name' => 'Claude']).' - '.config('app.name').'</title>', false)
        ->assertSee(__('mcp.authorize.heading', ['name' => 'Claude']))
        ->assertSee($user->email)
        ->assertSee(route('passport.authorizations.approve'), false);
});

test('a guest is sent to the login page before the consent screen', function () {
    $client = Client::factory()->asPublic()->create();

    $this->get(route('passport.authorizations.authorize', authorizationQuery($client)))
        ->assertRedirect(route('login'));
});
