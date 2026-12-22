<?php

namespace App\Actions;

use App\Enums\SettingField;
use App\Enums\SystemRole;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Finishes the first-run setup in one transaction: creates the permissions and the super admin role, the first user
 * with that role, and stores the settings, then marks the setup as completed so the wizard can no longer be reached.
 *
 * Only one request can complete it: the setup is checked again while holding a lock, so two wizards finished at the
 * same moment do not both create a super admin. The setup token is deleted afterwards.
 */
class CompleteSetup
{
    public const string LOCK_KEY = 'setup.completing';

    private const int LOCK_SECONDS = 30;

    public function __construct(
        private readonly CheckSetupStatus $checkSetupStatus,
        private readonly SetupToken $setupToken,
    ) {}

    /**
     * @param  array{name: string, email: string, password: string}  $admin
     * @param  array<string, mixed>  $settings  the already normalized values, keyed by setting name (see SettingField)
     *
     * @throws LogicException when the setup is completed already, or is being completed by another request
     */
    public function __invoke(array $admin, array $settings): User
    {
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new LogicException('The setup is being completed by another request.');
        }

        try {
            if (($this->checkSetupStatus)()) {
                throw new LogicException('The setup has already been completed.');
            }

            $user = DB::transaction(function () use ($admin, $settings): User {
                app(PermissionSeeder::class)->run();

                $user = User::query()->create([
                    'name' => $admin['name'],
                    'email' => $admin['email'],
                    'password' => $admin['password'],
                ]);

                $user->forceFill(['email_verified_at' => now()])->save();
                $user->assignRole(SystemRole::SuperAdmin->value);

                foreach ($settings as $name => $value) {
                    Setting::setValue($name, $value, encrypted: SettingField::from($name)->isEncrypted());
                }

                Setting::setValue(CheckSetupStatus::COMPLETED_SETTING, now()->toIso8601String());

                return $user;
            });

            Cache::forever(CheckSetupStatus::CACHE_KEY, true);
        } finally {
            $lock->release();
        }

        $this->setupToken->forget();

        return $user;
    }
}
