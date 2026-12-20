<?php

namespace App\Enums;

/**
 * Roles the application itself relies on: they are created by PermissionSeeder and cannot be renamed or deleted.
 */
enum SystemRole: string
{
    /**
     * Has every permission, including those added later (see the Gate::before callback in AppServiceProvider).
     */
    case SuperAdmin = 'super-admin';
}
