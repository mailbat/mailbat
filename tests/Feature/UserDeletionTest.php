<?php

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\EmailImage;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

test('a user is deleted after confirming, signed out everywhere, and what they uploaded stays', function () {
    $this->actingAs(userWithPermissions(Permission::UsersView, Permission::UsersDelete));
    $user = User::factory()->create(['name' => 'Kiss Anna', 'email' => 'anna@example.com'])->assignRole(Role::create(['name' => 'Szerkesztő']));
    $image = EmailImage::factory()->create(['user_id' => $user->id]);
    DB::table('sessions')->insert(['id' => 'anna-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);

    Livewire::test('pages::users.index-page')
        ->call('confirmDelete', $user->id)
        ->assertDispatched('open-modal', name: 'delete-user')
        ->assertSee(__('users.delete.message', ['name' => 'Kiss Anna', 'email' => 'anna@example.com']))
        ->call('deleteUser')
        ->assertDontSee('anna@example.com');

    expect($user->fresh())->toBeNull()
        ->and(DB::table('sessions')->where('id', 'anna-session')->exists())->toBeFalse()
        ->and(DB::table('model_has_roles')->where('model_id', $user->id)->exists())->toBeFalse()
        ->and($image->fresh())->not->toBeNull()->user_id->toBeNull();
});

test('deleting needs the delete permission', function () {
    $this->actingAs(userWithPermissions(Permission::UsersView, Permission::UsersUpdate, Permission::UsersCreate));
    $user = User::factory()->create();

    Livewire::test('pages::users.index-page')
        ->assertDontSeeHtml('data-test="delete-user"')
        ->call('confirmDelete', $user->id)
        ->assertForbidden();

    Livewire::test('pages::users.index-page')
        ->set('userToDelete', $user->id)
        ->call('deleteUser')
        ->assertForbidden();

    expect($user->fresh())->not->toBeNull();
});

test('nobody can delete themselves', function () {
    $this->actingAs($admin = superAdmin());
    superAdmin();

    Livewire::test('pages::users.index-page')
        ->call('confirmDelete', $admin->id)
        ->assertNotDispatched('open-modal')
        ->set('userToDelete', $admin->id)
        ->call('deleteUser');

    expect($admin->fresh())->not->toBeNull();
});

test('only super admins may delete a super admin', function () {
    $other = superAdmin();
    superAdmin();
    $this->actingAs(userWithPermissions(Permission::UsersView, Permission::UsersDelete));

    Livewire::test('pages::users.index-page')
        ->call('confirmDelete', $other->id)
        ->assertNotDispatched('open-modal')
        ->set('userToDelete', $other->id)
        ->call('deleteUser');

    expect($other->fresh())->not->toBeNull();

    $this->actingAs(superAdmin());

    Livewire::test('pages::users.index-page')
        ->call('confirmDelete', $other->id)
        ->call('deleteUser');

    expect($other->fresh())->toBeNull();
});

test('the last super admin cannot be deleted', function () {
    $lastSuperAdmin = superAdmin();
    $deleter = userWithPermissions(Permission::UsersView, Permission::UsersDelete);
    $deleter->assignRole(SystemRole::SuperAdmin->value);
    $this->actingAs($deleter);

    // Two super admins: one of them may go.
    expect($lastSuperAdmin->deletionBlockedReasonFor($deleter))->toBeNull();

    $deleter->removeRole(SystemRole::SuperAdmin->value);
    $this->actingAs($deleter->fresh());

    expect($lastSuperAdmin->deletionBlockedReasonFor($deleter->fresh()))->toBe(__('users.delete.blocked.last_super_admin'));

    Livewire::test('pages::users.index-page')
        ->set('userToDelete', $lastSuperAdmin->id)
        ->call('deleteUser');

    expect($lastSuperAdmin->fresh())->not->toBeNull();
});
