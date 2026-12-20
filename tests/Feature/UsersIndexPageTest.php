<?php

use App\Models\User;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $this->get(route('users.index'))->assertRedirect(route('login'));
});

test('authenticated users can visit the users page', function () {
    $user = User::factory()->create(['name' => 'Kiss Anna']);
    $this->actingAs($user);

    $this->get(route('users.index'))
        ->assertOk()
        ->assertSee('<title>'.__('users.meta.title').' - '.config('app.name').'</title>', false)
        ->assertSee('Kiss Anna');
});

test('users can be searched by name or email', function () {
    $this->actingAs(User::factory()->create(['name' => 'Admin', 'email' => 'admin@example.com']));
    User::factory()->create(['name' => 'Kiss Anna', 'email' => 'anna@example.com']);
    User::factory()->create(['name' => 'Nagy Peter', 'email' => 'peter@test.hu']);

    Livewire::test('pages::users.index-page')
        ->set('search', 'Anna')
        ->assertSee('anna@example.com')
        ->assertDontSee('peter@test.hu')
        ->set('search', 'test.hu')
        ->assertSee('Nagy Peter')
        ->assertDontSee('Kiss Anna')
        ->set('search', 'nincs ilyen')
        ->assertSee(__('users.empty'));
});

test('users can be sorted and sorting a column twice flips the direction', function () {
    $this->actingAs(User::factory()->create(['name' => 'Bence']));
    User::factory()->create(['name' => 'Aladar']);
    User::factory()->create(['name' => 'Csaba']);

    Livewire::test('pages::users.index-page')
        ->assertSeeInOrder(['Aladar', 'Bence', 'Csaba'])
        ->call('sort', 'name')
        ->assertSet('sortDirection', 'desc')
        ->assertSeeInOrder(['Csaba', 'Bence', 'Aladar']);
});

test('only whitelisted columns can be sorted by', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::users.index-page')
        ->call('sort', 'password')
        ->assertSet('sortBy', 'name')
        ->set('sortBy', 'password')
        ->assertOk();
});

test('users are paginated', function () {
    $this->actingAs(User::factory()->create());
    User::factory()->count(20)->create();

    Livewire::test('pages::users.index-page')
        ->assertSee(__('Showing :first to :last of :total results', ['first' => 1, 'last' => 15, 'total' => 21]))
        ->call('nextPage')
        ->assertSee(__('Showing :first to :last of :total results', ['first' => 16, 'last' => 21, 'total' => 21]));
});
