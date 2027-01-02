<?php

use App\Models\User;
use Laravel\Passport\Client;
use Livewire\Livewire;

test('the page shows the address of the mcp server', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('ai-apps.edit'))
        ->assertOk()
        ->assertSee(route('mcp'))
        ->assertSee(__('account_settings.ai_apps.connected.empty'));
});

test('only the apps the user connected and that still have access are listed', function () {
    $user = User::factory()->create();
    aiAppToken($user, Client::factory()->create(['name' => 'Assistant One']));
    aiAppToken($user, Client::factory()->create(['name' => 'Assistant Two']), expiresAt: '-1 day');
    aiAppToken($user, Client::factory()->create(['name' => 'Revoked app']), revoked: true);
    aiAppToken($user, Client::factory()->create(['name' => 'Expired app']), expiresAt: '-2 days', refreshExpiresAt: '-1 day');
    aiAppToken(User::factory()->create(), Client::factory()->create(['name' => 'Someone else’s app']));

    Livewire::actingAs($user)
        ->test('pages::settings.ai-apps')
        ->assertSee(['Assistant One', 'Assistant Two'])
        ->assertDontSee(['Revoked app', 'Expired app', 'Someone else’s app']);
});

test('revoking an app revokes its access and refresh tokens', function () {
    $user = User::factory()->create();
    $app = Client::factory()->create(['name' => 'Assistant One']);
    $tokens = [aiAppToken($user, $app), aiAppToken($user, $app, expiresAt: '-1 day')];

    Livewire::actingAs($user)
        ->test('pages::settings.ai-apps')
        ->call('confirmRevoke', $app->id)
        ->call('revoke')
        ->assertDontSee('Assistant One');

    foreach ($tokens as $token) {
        expect($token->fresh()->revoked)->toBeTrue()
            ->and($token->refreshToken()->first()->revoked)->toBeTrue();
    }
});

test('a user cannot revoke the app of another user', function () {
    $other = User::factory()->create();
    $app = Client::factory()->create();
    $token = aiAppToken($other, $app);

    Livewire::actingAs(User::factory()->create())
        ->test('pages::settings.ai-apps')
        ->call('confirmRevoke', $app->id)
        ->assertSet('appToRevoke', null)
        ->set('appToRevoke', $app->id)
        ->call('revoke');

    expect($token->fresh()->revoked)->toBeFalse();
});
