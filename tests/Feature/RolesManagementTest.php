<?php

use App\Enums\Permission;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

test('guests are redirected to the login page', function () {
    $this->get(route('roles.index'))->assertRedirect(route('login'));
    $this->get(route('roles.create'))->assertRedirect(route('login'));
});

test('the roles page lists the roles with their permission and user counts', function () {
    $user = User::factory()->create();
    $role = Role::create(['name' => 'Editor'])->givePermissionTo(Permission::UsersView->value, Permission::UsersUpdate->value);
    $user->assignRole($role);
    $this->actingAs($user);

    $this->get(route('roles.index'))
        ->assertOk()
        ->assertSee('<title>'.__('roles.meta.title').' - '.config('app.name').'</title>', false)
        ->assertSeeInOrder(['Editor', '2 / '.count(Permission::cases()), '1']);
});

test('a role can be created with permissions', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::roles.form-page')
        ->set('name', '  Editor  ')
        ->set('selectedPermissions', [Permission::UsersView->value, Permission::RolesView->value])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('roles.index'));

    $role = Role::findByName('Editor', 'web');

    expect($role->permissions->pluck('name')->sort()->values()->all())
        ->toBe([Permission::RolesView->value, Permission::UsersView->value]);
});

test('a role can be renamed and its permissions changed', function () {
    $this->actingAs(User::factory()->create());
    $role = Role::create(['name' => 'Editor'])->givePermissionTo(Permission::UsersView->value);

    Livewire::test('pages::roles.form-page', ['role' => $role])
        ->assertSet('name', 'Editor')
        ->assertSet('selectedPermissions', [Permission::UsersView->value])
        ->set('name', 'Moderator')
        ->set('selectedPermissions', [Permission::UsersDelete->value])
        ->call('save')
        ->assertHasNoErrors();

    $role->refresh();

    expect($role->name)->toBe('Moderator')
        ->and($role->permissions->pluck('name')->all())->toBe([Permission::UsersDelete->value]);
});

test('the edit page can be visited', function () {
    $this->actingAs(User::factory()->create());
    $role = Role::create(['name' => 'Editor']);

    $this->get(route('roles.edit', $role))
        ->assertOk()
        ->assertSee(__('roles.meta.edit_title'))
        ->assertSee(__('roles.form.delete'));
});

test('role names are required and unique', function () {
    $this->actingAs(User::factory()->create());
    Role::create(['name' => 'Editor']);

    Livewire::test('pages::roles.form-page')
        ->set('name', '')
        ->call('save')
        ->assertHasErrors(['name' => 'required'])
        ->set('name', 'Editor')
        ->call('save')
        ->assertHasErrors(['name' => 'unique']);
});

test('only defined permissions can be given to a role', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::roles.form-page')
        ->set('name', 'Editor')
        ->set('selectedPermissions', ['something.else'])
        ->call('save')
        ->assertHasErrors(['selectedPermissions.0']);

    expect(Role::count())->toBe(0);
});

test('the permissions of a group can be selected and cleared at once', function () {
    $this->actingAs(User::factory()->create());

    $usersPermissions = [
        Permission::UsersView->value,
        Permission::UsersCreate->value,
        Permission::UsersUpdate->value,
        Permission::UsersDelete->value,
    ];

    Livewire::test('pages::roles.form-page')
        ->set('selectedPermissions', [Permission::UsersView->value, Permission::RolesView->value])
        ->call('toggleGroup', 'users')
        ->assertSet('selectedPermissions', [Permission::UsersView->value, Permission::RolesView->value, ...array_slice($usersPermissions, 1)])
        ->call('toggleGroup', 'users')
        ->assertSet('selectedPermissions', [Permission::RolesView->value]);
});

test('a role can be deleted', function () {
    $this->actingAs(User::factory()->create());
    $role = Role::create(['name' => 'Editor']);

    Livewire::test('pages::roles.form-page', ['role' => $role])
        ->call('delete')
        ->assertRedirect(route('roles.index'));

    expect(Role::count())->toBe(0);
});

test('the users submenu is open on the roles page', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('roles.index'))
        ->assertSee('x-data="{ isOpen: true }"', false)
        ->assertSee(route('users.index'))
        ->assertSee(route('roles.index'));

    $this->get(route('dashboard'))
        ->assertSee('x-data="{ isOpen: false }"', false);
});
