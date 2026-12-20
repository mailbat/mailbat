<?php

namespace Database\Seeders;

use App\Enums\Permission as PermissionEnum;
use App\Enums\SystemRole;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    /**
     * Create every permission defined in the Permission enum and the system roles, giving the super admin all of them.
     * Safe to run again after adding new cases.
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (PermissionEnum::cases() as $permission) {
            Permission::findOrCreate($permission->value, 'web');
        }

        Role::findOrCreate(SystemRole::SuperAdmin->value, 'web')
            ->syncPermissions(PermissionEnum::values());
    }
}
