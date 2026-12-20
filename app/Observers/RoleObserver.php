<?php

namespace App\Observers;

use App\Enums\SystemRole;
use App\Models\Role;
use LogicException;

/**
 * Protects the system roles, which the application relies on by name, from being renamed or deleted.
 */
class RoleObserver
{
    /**
     * Handle the Role "updating" event.
     *
     * @throws LogicException
     */
    public function updating(Role $role): void
    {
        if ($role->isDirty('name') && SystemRole::tryFrom($role->getOriginal('name')) !== null) {
            throw new LogicException("The [{$role->getOriginal('name')}] system role cannot be renamed.");
        }
    }

    /**
     * Handle the Role "deleting" event.
     *
     * @throws LogicException
     */
    public function deleting(Role $role): void
    {
        if ($role->isSystemRole()) {
            throw new LogicException("The [{$role->name}] system role cannot be deleted.");
        }
    }
}
