<?php

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Livewire\Livewire;

test('users without permissions cannot open the user and role pages', function () {
    $this->actingAs(userWithPermissions());
    $user = User::factory()->create();
    $role = Role::create(['name' => 'Editor']);

    $this->get(route('users.index'))->assertForbidden();
    $this->get(route('users.roles', $user))->assertForbidden();
    $this->get(route('roles.index'))->assertForbidden();
    $this->get(route('roles.create'))->assertForbidden();
    $this->get(route('roles.edit', $role))->assertForbidden();
});

test('the sidebar only shows the pages the user may open', function () {
    $this->actingAs(userWithPermissions());

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee(route('users.index'))
        ->assertDontSee(route('roles.index'));

    $this->actingAs(userWithPermissions(Permission::RolesView));

    $this->get(route('dashboard'))
        ->assertDontSee(route('users.index'))
        ->assertSee(route('roles.index'));
});

test('users who may only view users do not get the role assignment', function () {
    $this->actingAs(userWithPermissions(Permission::UsersView));
    $user = User::factory()->create();

    $this->get(route('users.index'))
        ->assertOk()
        ->assertDontSee(route('users.roles', $user));

    Livewire::test('pages::users.roles-page', ['user' => $user])
        ->call('save')
        ->assertForbidden();
});

test('users who may only view roles cannot create, edit or delete them', function () {
    $this->actingAs(userWithPermissions(Permission::RolesView));
    $role = Role::create(['name' => 'Editor']);

    $this->get(route('roles.index'))
        ->assertOk()
        ->assertDontSee(route('roles.create'))
        ->assertDontSee(route('roles.edit', $role));

    Livewire::test('pages::roles.form-page')
        ->set('name', 'New role')
        ->call('save')
        ->assertForbidden();

    Livewire::test('pages::roles.form-page', ['role' => $role])
        ->call('save')
        ->assertForbidden();

    Livewire::test('pages::roles.form-page', ['role' => $role])
        ->call('delete')
        ->assertForbidden();

    expect(Role::where('name', 'New role')->exists())->toBeFalse()
        ->and($role->fresh())->not->toBeNull();
});

test('roles can be edited without the delete permission, but not deleted', function () {
    $this->actingAs(userWithPermissions(Permission::RolesView, Permission::RolesUpdate));
    $role = Role::create(['name' => 'Editor']);

    $this->get(route('roles.edit', $role))
        ->assertOk()
        ->assertDontSee(__('roles.form.delete'));

    Livewire::test('pages::roles.form-page', ['role' => $role])
        ->set('name', 'Moderator')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test('pages::roles.form-page', ['role' => $role->fresh()])
        ->call('delete')
        ->assertForbidden();

    expect($role->fresh()->name)->toBe('Moderator');
});

test('only super admins can give or take the super admin role', function () {
    $this->actingAs(userWithPermissions(Permission::UsersView, Permission::UsersUpdate));
    $user = User::factory()->create();
    $superAdmin = User::factory()->create()->assignRole(SystemRole::SuperAdmin->value);
    User::factory()->create()->assignRole(SystemRole::SuperAdmin->value);
    Role::create(['name' => 'Editor']);

    Livewire::test('pages::users.roles-page', ['user' => $user])
        ->set('selectedRoles', [SystemRole::SuperAdmin->value])
        ->call('save')
        ->assertHasErrors(['selectedRoles']);

    Livewire::test('pages::users.roles-page', ['user' => $superAdmin])
        ->set('selectedRoles', [])
        ->call('save')
        ->assertHasErrors(['selectedRoles']);

    Livewire::test('pages::users.roles-page', ['user' => $superAdmin])
        ->set('selectedRoles', [SystemRole::SuperAdmin->value, 'Editor'])
        ->call('save')
        ->assertHasNoErrors();

    expect($user->fresh()->hasRole(SystemRole::SuperAdmin->value))->toBeFalse()
        ->and($superAdmin->fresh()->getRoleNames()->sort()->values()->all())->toBe(['Editor', SystemRole::SuperAdmin->value]);
});
