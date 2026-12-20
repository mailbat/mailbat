<?php

namespace App\Models;

use App\Enums\SystemRole;
use App\Observers\RoleObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * @property int $id
 * @property string $name
 * @property string $guard_name
 */
#[ObservedBy(RoleObserver::class)]
class Role extends SpatieRole
{
    /**
     * Whether the application relies on this role, so it cannot be renamed or deleted (see RoleObserver).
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
