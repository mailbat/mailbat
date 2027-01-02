<?php

use App\Enums\Permission;
use App\Models\User;
use Laravel\Passport\Client;
use Laravel\Passport\Token;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $this->get(route('ai-apps.index'))->assertRedirect(route('login'));
});

test('users without the view permission cannot open the page or see it in the sidebar', function () {
    $this->actingAs(userWithPermissions(Permission::ApiTokensView));

    $this->get(route('ai-apps.index'))->assertForbidden();
    $this->get(route('dashboard'))->assertDontSee(route('ai-apps.index'));
});

test('the page lists the ai apps of every user, with whether the app was identified', function () {
    $anna = User::factory()->create(['name' => 'Anna Kovács', 'email' => 'anna@example.com']);
    $bela = User::factory()->create(['name' => 'Béla Nagy']);
    $registered = Client::factory()->asPublic()->create(['name' => 'Assistant One']);
    $identified = Client::factory()->asPublic()->create(['name' => 'Assistant Two', 'metadata_document_url' => 'https://claude.ai/oauth/client.json']);
    $disconnected = Client::factory()->asPublic()->create(['name' => 'Assistant Three']);
    aiAppToken($anna, $registered);
    aiAppToken($bela, $identified);
    aiAppToken($bela, $disconnected, revoked: true);

    $this->actingAs(userWithPermissions(Permission::AiAppsView));
    $this->get(route('dashboard'))->assertSee(route('ai-apps.index'));

    $this->get(route('ai-apps.index'))
        ->assertOk()
        ->assertSeeInOrder(['Assistant One', __('ai_apps.unverified'), 'Anna Kovács', 'anna@example.com', 'Assistant Two', __('ai_apps.verified', ['host' => 'claude.ai']), 'Béla Nagy'])
        ->assertDontSee('Assistant Three')
        ->assertDontSee('data-test="revoke-ai-app"', false);
});

test('an admin revokes the ai app of another user, and only that one', function () {
    $anna = User::factory()->create(['name' => 'Anna Kovács']);
    $bela = User::factory()->create();
    $app = Client::factory()->asPublic()->create(['name' => 'Assistant One']);
    $annasToken = aiAppToken($anna, $app);
    $belasToken = aiAppToken($bela, $app);

    $this->actingAs(userWithPermissions(Permission::AiAppsView, Permission::AiAppsRevoke));

    Livewire::test('pages::ai-apps.index-page')
        ->assertSee('data-test="revoke-ai-app"', false)
        ->call('confirmRevoke', $anna->id, $app->id)
        ->assertSee(__('ai_apps.revoke.message', ['name' => 'Assistant One', 'user' => 'Anna Kovács']))
        ->call('revoke')
        ->assertHasNoErrors();

    expect($annasToken->refresh()->revoked)->toBeTrue()
        ->and($annasToken->refreshToken->revoked)->toBeTrue()
        ->and($belasToken->refresh()->revoked)->toBeFalse();
});

test('an app that is not connected to the user cannot be revoked for them', function () {
    $anna = User::factory()->create();
    $bela = User::factory()->create();
    $app = Client::factory()->asPublic()->create();
    $belasToken = aiAppToken($bela, $app);

    $this->actingAs(userWithPermissions(Permission::AiAppsView, Permission::AiAppsRevoke));

    Livewire::test('pages::ai-apps.index-page')
        ->call('confirmRevoke', $anna->id, $app->id)
        ->assertSet('connectionToRevoke', null)
        ->call('revoke');

    expect($belasToken->refresh()->revoked)->toBeFalse();
});

test('users who may only view the ai apps cannot revoke them', function () {
    $app = Client::factory()->asPublic()->create();
    $token = aiAppToken(User::factory()->create(), $app);

    $this->actingAs(userWithPermissions(Permission::AiAppsView));

    Livewire::test('pages::ai-apps.index-page')
        ->call('confirmRevoke', $token->user_id, $app->id)
        ->assertForbidden();

    expect(Token::query()->whereKey($token->id)->value('revoked'))->toBeFalsy();
});

test('the page says when no app is connected', function () {
    $this->actingAs(userWithPermissions(Permission::AiAppsView))
        ->get(route('ai-apps.index'))
        ->assertOk()
        ->assertSee(__('ai_apps.empty'));
});
