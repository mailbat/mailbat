<?php

use App\Enums\Locale;
use App\Enums\Permission;
use App\Models\MailingList;
use App\Models\User;
use Livewire\Livewire;

test('the language can be chosen on the appearance page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertSee('data-test="locale-hu"', false)
        ->assertSee('data-test="locale-en"', false);

    Livewire::actingAs($user)
        ->test('pages::settings.appearance')
        ->call('setLocale', 'en')
        ->assertRedirect(route('appearance.edit'));

    expect($user->refresh()->locale)->toBe('en');
});

test('an unknown language is ignored', function () {
    $user = User::factory()->create(['locale' => 'hu']);

    Livewire::actingAs($user)
        ->test('pages::settings.appearance')
        ->call('setLocale', 'xx')
        ->assertNoRedirect();

    expect($user->refresh()->locale)->toBe('hu');
});

test('the interface is shown in the language of the user', function () {
    $user = User::factory()->create();
    $user->forceFill(['locale' => 'en'])->save();

    $this->actingAs($user)->get(route('appearance.edit'))->assertSee('Choose the language the interface is shown in');

    $user->forceFill(['locale' => 'hu'])->save();

    $this->actingAs($user)->get(route('appearance.edit'))->assertSee('Válaszd ki, milyen nyelven jelenjen meg a felület');
});

test('the dates are shown in the format of the language of the user', function () {
    $user = userWithPermissions(Permission::ListsView);
    MailingList::factory()->create(['created_at' => '2026-12-18 14:08:00']);

    $user->forceFill(['locale' => 'en'])->save();
    $this->actingAs($user)->get(route('lists.index'))->assertSee('Dec 18, 2026');

    $user->forceFill(['locale' => 'hu'])->save();
    $this->actingAs($user)->get(route('lists.index'))->assertSee('2026. 12. 18.');
});

test('users without a chosen language get the default one', function () {
    config(['app.locale' => 'hu']);
    app()->setLocale('hu');

    $this->actingAs(User::factory()->create())
        ->get(route('appearance.edit'))
        ->assertSee('Válaszd ki, milyen nyelven jelenjen meg a felület');
});

test('every locale has a folder of translations', function (Locale $locale) {
    expect(is_dir(lang_path($locale->value)))->toBeTrue();
})->with(Locale::cases());

test('the sidebar labels are plain text in every language', function (Locale $locale) {
    $user = User::factory()->create();
    $user->forceFill(['locale' => $locale->value])->save();

    $this->actingAs($user)->get(route('dashboard'))->assertOk();
})->with(Locale::cases());
