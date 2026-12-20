<?php

namespace App\Models;

use App\Enums\SystemRole;
use LogicException;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * @property int $id
 * @property string $name
 * @property string $guard_name
 */
class Role extends SpatieRole
{
    protected static function booted(): void
    {
        static::updating(function (Role $role): void {
            if ($role->isDirty('name') && SystemRole::tryFrom($role->getOriginal('name')) !== null) {
                throw new LogicException("The [{$role->getOriginal('name')}] system role cannot be renamed.");
            }
        });

        static::deleting(function (Role $role): void {
            if ($role->isSystemRole()) {
                throw new LogicException("The [{$role->name}] system role cannot be deleted.");
            }
        });
    }

    /**
     * Whether the application relies on this role, so it cannot be renamed or deleted.
     */
    public function isSystemRole(): bool
    {
        return SystemRole::tryFrom($this->name) !== null;
    }

    /**
     * Whether this is the super admin role, which has every permission.
     */
    public function isSuperAdmin(): bool
    {
        return $this->name === SystemRole::SuperAdmin->value;
    }
}
