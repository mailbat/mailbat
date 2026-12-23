<?php

use App\Actions\CheckSetupStatus;
use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    // Most tests are about an application that is already set up; the setup tests clear this.
    ->beforeEach(fn () => Cache::forever(CheckSetupStatus::CACHE_KEY, true))
    ->in('Feature', 'Browser');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Create a user with the super admin role, seeding the permissions and system roles first if needed.
 *
 * @param  array<string, mixed>  $attributes
 */
function superAdmin(array $attributes = []): User
{
    if (Role::where('name', SystemRole::SuperAdmin->value)->doesntExist()) {
        test()->seed(PermissionSeeder::class);
    }

    return User::factory()->create($attributes)->assignRole(SystemRole::SuperAdmin->value);
}

/**
 * Create a user whose only role grants exactly the given permissions.
 */
function userWithPermissions(Permission ...$permissions): User
{
    test()->seed(PermissionSeeder::class);

    $role = Role::create(['name' => 'role-'.Str::random(8)])
        ->givePermissionTo(array_map(fn (Permission $permission): string => $permission->value, $permissions));

    return User::factory()->create()->assignRole($role);
}
