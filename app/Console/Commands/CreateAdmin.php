<?php

namespace App\Console\Commands;

use App\Actions\CheckSetupStatus;
use App\Actions\CompleteSetup;
use App\Concerns\PasswordValidationRules;
use App\Enums\SystemRole;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Creates a super admin from the command line. On a new installation this completes the first-run setup instead of
 * the wizard (the settings keep their defaults, and are changed later in the System settings); on one that is set up
 * already it adds another super admin, e.g. when nobody can sign in any more.
 *
 * With --initial it only acts on a new installation, so it can run on every start of a container: the Docker image
 * calls it with the MAILBAT_ADMIN_* variables.
 */
#[Signature('mailbat:create-admin
    {--name= : The name of the admin}
    {--email= : The email address the admin signs in with}
    {--password= : The password (asked for when left out)}
    {--initial : Only create the admin when the setup is not completed yet; otherwise do nothing}')]
#[Description('Create a super admin (on a new installation: complete the setup with it)')]
class CreateAdmin extends Command
{
    use PasswordValidationRules;

    public function handle(CheckSetupStatus $checkSetupStatus, CompleteSetup $completeSetup): int
    {
        $isSetUp = $checkSetupStatus();

        if ($isSetUp && $this->option('initial')) {
            $this->components->info('The setup is already completed: no admin was created.');

            return self::SUCCESS;
        }

        $name = trim((string) ($this->option('name') ?? ($this->input->isInteractive() ? $this->ask('Name') : '')));
        $email = mb_strtolower(trim((string) ($this->option('email') ?? ($this->input->isInteractive() ? $this->ask('Email address') : ''))));
        $password = (string) $this->option('password');
        $passwordConfirmation = $password;

        if ($password === '' && $this->input->isInteractive()) {
            $password = (string) $this->secret('Password');
            $passwordConfirmation = (string) $this->secret('Password again');
        }

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'password' => $this->passwordRules(),
        ], attributes: [
            'name' => __('setup.account.name'),
            'email' => __('setup.account.email'),
            'password' => __('setup.account.password'),
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        $admin = ['name' => $name, 'email' => $email, 'password' => $password];

        if ($isSetUp) {
            $this->createSuperAdmin($admin);
        } else {
            $completeSetup($admin, []);
        }

        $this->components->info("The super admin {$email} was created. Sign in at ".route('login'));

        return self::SUCCESS;
    }

    /**
     * @param  array{name: string, email: string, password: string}  $admin
     */
    private function createSuperAdmin(array $admin): void
    {
        DB::transaction(function () use ($admin): void {
            $user = User::query()->create($admin);

            $user->forceFill(['email_verified_at' => now()])->save();
            $user->assignRole(SystemRole::SuperAdmin->value);
        });
    }
}
