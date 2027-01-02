<?php

use App\Actions\CheckSetupStatus;
use App\Actions\DatabaseDump;
use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\MailingList;
use App\Models\Role;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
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
 * The membership of the subscriber on the list, with its consent columns.
 */
function membershipOf(Subscriber $subscriber, MailingList $mailingList): object
{
    return $subscriber->mailingLists()->whereKey($mailingList->id)->firstOrFail()->pivot;
}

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

/**
 * Swap the database tools of the backups for a fake: a dump holds the given SQL, and a loaded dump is recorded instead
 * of replacing the test database. With a failure, loading throws it.
 */
function fakeDatabaseDump(string $sql = "-- dump\n", ?Throwable $loadFailure = null): DatabaseDump
{
    $fake = new class($sql, $loadFailure) extends DatabaseDump
    {
        /**
         * The contents of the dumps loaded, in order.
         *
         * @var list<string>
         */
        public array $loadedDumps = [];

        public function __construct(private string $sql, private ?Throwable $loadFailure) {}

        public function create(string $path): void
        {
            file_put_contents($path, $this->sql);
        }

        public function load(string $path): void
        {
            if (! is_null($this->loadFailure)) {
                throw $this->loadFailure;
            }

            $this->loadedDumps[] = (string) file_get_contents($path);
        }
    };

    app()->instance(DatabaseDump::class, $fake);

    return $fake;
}

/**
 * An access token of the app for the user, with a refresh token unless it is null.
 */
function aiAppToken(User $user, Client $app, string $expiresAt = '+15 days', ?string $refreshExpiresAt = '+30 days', bool $revoked = false): Token
{
    $token = Token::query()->forceCreate([
        'id' => Str::random(80),
        'user_id' => $user->id,
        'client_id' => $app->id,
        'scopes' => ['mcp:use'],
        'revoked' => $revoked,
        'expires_at' => now()->modify($expiresAt),
    ]);

    if (! is_null($refreshExpiresAt)) {
        RefreshToken::query()->forceCreate([
            'id' => Str::random(80),
            'access_token_id' => $token->id,
            'revoked' => $revoked,
            'expires_at' => now()->modify($refreshExpiresAt),
        ]);
    }

    return $token;
}
