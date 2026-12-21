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
 */
class CompleteSetup
{
    public function __construct(private readonly CheckSetupStatus $checkSetupStatus) {}

    /**
     * @param  array{name: string, email: string, password: string}  $admin
     * @param  array<string, mixed>  $settings  the already normalized values, keyed by setting name (see SettingField)
     */
    public function __invoke(array $admin, array $settings): User
    {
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

        return $user;
    }
}
