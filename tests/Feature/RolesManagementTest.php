<?php

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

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

    expect(Role::where('name', 'Editor')->exists())->toBeFalse();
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

    expect(Role::where('name', 'Editor')->exists())->toBeFalse();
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

test('the super admin system role is seeded with every permission', function () {
    $superAdmin = Role::findByName(SystemRole::SuperAdmin->value, 'web');

    expect($superAdmin->isSystemRole())->toBeTrue()
        ->and($superAdmin->permissions->pluck('name')->sort()->values()->all())
        ->toBe(collect(Permission::values())->sort()->values()->all());
});

test('the super admin passes every authorization check', function () {
    $superAdmin = User::factory()->create()->assignRole(SystemRole::SuperAdmin->value);
    $user = User::factory()->create();

    expect($superAdmin->can(Permission::RolesDelete->value))->toBeTrue()
        ->and($superAdmin->can('a-permission-added-later'))->toBeTrue()
        ->and($user->can(Permission::RolesDelete->value))->toBeFalse();
});

test('the super admin role is marked as a system role in the list', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('roles.index'))
        ->assertSeeInOrder([SystemRole::SuperAdmin->value, __('roles.system')]);
});

test('the super admin role cannot be deleted or changed on its page', function () {
    $this->actingAs(User::factory()->create());
    $superAdmin = Role::findByName(SystemRole::SuperAdmin->value, 'web');

    Livewire::test('pages::roles.form-page', ['role' => $superAdmin])
        ->assertSee(__('roles.form.system_role_notice'))
        ->assertDontSee(__('roles.form.delete'))
        ->assertSet('selectedPermissions', Permission::values())
        ->call('delete')
        ->assertForbidden();

    Livewire::test('pages::roles.form-page', ['role' => $superAdmin])
        ->set('name', 'renamed')
        ->set('selectedPermissions', [])
        ->call('save')
        ->assertForbidden();

    $superAdmin->refresh();

    expect($superAdmin->name)->toBe(SystemRole::SuperAdmin->value)
        ->and($superAdmin->permissions)->toHaveCount(count(Permission::cases()));
});

test('the super admin role cannot be deleted or renamed through the model either', function () {
    $superAdmin = Role::findByName(SystemRole::SuperAdmin->value, 'web');

    expect(fn () => $superAdmin->delete())->toThrow(LogicException::class)
        ->and(fn () => $superAdmin->update(['name' => 'renamed']))->toThrow(LogicException::class)
        ->and(Role::where('name', SystemRole::SuperAdmin->value)->exists())->toBeTrue();
});

test('the admin seeder gives the admin the super admin role', function () {
    $this->seed(AdminSeeder::class);

    expect(User::where('email', 'admin@admin.com')->first()->hasRole(SystemRole::SuperAdmin->value))->toBeTrue();
});
