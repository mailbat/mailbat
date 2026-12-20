<?php

use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

test('guests are redirected to the login page', function () {
    $user = User::factory()->create();

    $this->get(route('users.roles', $user))->assertRedirect(route('login'));
});

test('the roles page of a user can be visited from the users list', function () {
    $this->actingAs(User::factory()->create());
    $user = User::factory()->create(['name' => 'Kiss Anna']);
    Role::create(['name' => 'Editor']);

    $this->get(route('users.index'))->assertSee(route('users.roles', $user));

    $this->get(route('users.roles', $user))
        ->assertOk()
        ->assertSee('<title>'.__('users.roles.meta.title').' - '.config('app.name').'</title>', false)
        ->assertSee('Kiss Anna')
        ->assertSeeInOrder([SystemRole::SuperAdmin->value, 'Editor']);
});

test('roles can be given to and taken from a user', function () {
    $this->actingAs(User::factory()->create());
    $user = User::factory()->create();
    Role::create(['name' => 'Editor']);
    Role::create(['name' => 'Moderator']);
    $user->assignRole('Moderator');

    Livewire::test('pages::users.roles-page', ['user' => $user])
        ->assertSet('selectedRoles', ['Moderator'])
        ->set('selectedRoles', ['Editor'])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('users.index'));

    expect($user->fresh()->getRoleNames()->all())->toBe(['Editor']);
});

test('only existing roles can be given', function () {
    $this->actingAs(User::factory()->create());
    $user = User::factory()->create();

    Livewire::test('pages::users.roles-page', ['user' => $user])
        ->set('selectedRoles', ['does-not-exist'])
        ->call('save')
        ->assertHasErrors(['selectedRoles.0']);

    expect($user->fresh()->roles)->toBeEmpty();
});

test('the super admin role cannot be taken from the last super admin', function () {
    $this->actingAs(User::factory()->create());
    $superAdmin = User::factory()->create()->assignRole(SystemRole::SuperAdmin->value);

    Livewire::test('pages::users.roles-page', ['user' => $superAdmin])
        ->set('selectedRoles', [])
        ->call('save')
        ->assertHasErrors(['selectedRoles']);

    expect($superAdmin->fresh()->hasRole(SystemRole::SuperAdmin->value))->toBeTrue();
});

test('the super admin role can be taken away while another super admin remains', function () {
    $this->actingAs(User::factory()->create());
    $superAdmin = User::factory()->create()->assignRole(SystemRole::SuperAdmin->value);
    User::factory()->create()->assignRole(SystemRole::SuperAdmin->value);

    Livewire::test('pages::users.roles-page', ['user' => $superAdmin])
        ->set('selectedRoles', [])
        ->call('save')
        ->assertHasNoErrors();

    expect($superAdmin->fresh()->hasRole(SystemRole::SuperAdmin->value))->toBeFalse();
});
