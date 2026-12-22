<?php

use App\Enums\ApiAbility;
use App\Enums\Permission;
use App\Models\ApiToken;
use App\Models\User;
use Livewire\Livewire;

test('guests and users without permission cannot reach the page', function () {
    $this->get(route('api-tokens.index'))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions(Permission::SubscribersView));
    $this->get(route('api-tokens.index'))->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::ApiTokensView));
    $this->get(route('api-tokens.index'))->assertOk();
});

test('a created token is shown once in plain text and works against the API', function () {
    $this->actingAs(userWithPermissions(Permission::ApiTokensView, Permission::ApiTokensCreate));

    $page = Livewire::test('pages::api-tokens.index-page')
        ->set('name', 'Web shop')
        ->set('abilities', [ApiAbility::SubscribersWrite->value])
        ->set('expiresInDays', '30')
        ->call('create')
        ->assertHasNoErrors()
        ->assertSee('data-test="new-api-token"', false);

    $plainText = $page->get('newToken');
    $token = ApiToken::findByPlainText($plainText);

    expect($token->name)->toBe('Web shop')
        ->and($token->abilities)->toBe([ApiAbility::SubscribersWrite->value])
        ->and($token->expires_at->isFuture())->toBeTrue();

    $page->call('dismissNewToken')->assertSet('newToken', null)->assertDontSee($plainText);

    $this->withToken($plainText)->postJson(route('api.v1.subscribers.store'), ['email' => 'a@example.com'])->assertCreated();
});

test('the token form is validated', function () {
    $this->actingAs(userWithPermissions(Permission::ApiTokensView, Permission::ApiTokensCreate));

    Livewire::test('pages::api-tokens.index-page')
        ->set('name', '')
        ->set('abilities', [])
        ->set('expiresInDays', '7')
        ->call('create')
        ->assertHasErrors(['name', 'abilities', 'expiresInDays']);

    expect(ApiToken::query()->count())->toBe(0);
});

test('creating and revoking need their permissions', function () {
    $token = ApiToken::factory()->create();
    $this->actingAs(userWithPermissions(Permission::ApiTokensView));

    Livewire::test('pages::api-tokens.index-page')
        ->set('name', 'x')
        ->call('create')
        ->assertForbidden();

    Livewire::test('pages::api-tokens.index-page')->call('confirmRevoke', $token->uuid)->assertForbidden();
});

test('a revoked token stops working', function () {
    [$token, $plainText] = ApiToken::issue(User::factory()->create(), 'Web shop', ApiAbility::values());
    $this->actingAs(userWithPermissions(Permission::ApiTokensView, Permission::ApiTokensDelete));

    Livewire::test('pages::api-tokens.index-page')
        ->call('confirmRevoke', $token->uuid)
        ->call('revoke');

    expect(ApiToken::query()->count())->toBe(0);
    $this->withToken($plainText)->getJson(route('api.v1.lists.index'))->assertUnauthorized();
});

test('the page lists the endpoints of the API with the ability each needs', function () {
    $this->actingAs(userWithPermissions(Permission::ApiTokensView));

    $this->get(route('api-tokens.index'))
        ->assertOk()
        ->assertSee('data-test="api-reference"', false)
        ->assertSee('/api/v1/subscribers/{id}/lists/{list}')
        ->assertSee(ApiAbility::SubscribersDelete->value);
});
