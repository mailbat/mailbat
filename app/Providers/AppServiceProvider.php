<?php

namespace App\Providers;

use App\Enums\SettingField;
use App\Enums\SystemRole;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Head\Facades\Head;
use Laravel\Head\HeadBuilder;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureHead();
        $this->configureAuthorization();
        $this->configureMail();
    }

    /**
     * Apply the mail settings of the system settings page when the mail manager is first used, so the database is
     * only queried by requests that send mail. Settings that are not stored keep the .env configuration.
     */
    protected function configureMail(): void
    {
        if ($this->app->resolved('mail.manager')) {
            $this->applyMailSettings();
            $this->app->make('mail.manager')->purge();

            return;
        }

        $this->app->afterResolving('mail.manager', function (): void {
            $this->applyMailSettings();
        });
    }

    /**
     * Override the SMTP mailer and the sender with the stored mail settings. Storing an SMTP host makes SMTP the
     * default mailer.
     */
    protected function applyMailSettings(): void
    {
        try {
            $mailSettings = Setting::forGroup('mail');
        } catch (QueryException $exception) {
            // The settings table may not exist yet (e.g. before the first migration): keep the .env configuration.
            report($exception);

            return;
        }

        $setting = fn (SettingField $field): mixed => $mailSettings[$field->key()] ?? null;

        if (! is_null($host = $setting(SettingField::MailHost))) {
            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp.url' => null,
                'mail.mailers.smtp.host' => $host,
            ]);
        }

        $smtpOverrides = array_filter([
            'port' => $setting(SettingField::MailPort),
            'username' => $setting(SettingField::MailUsername),
            'password' => $setting(SettingField::MailPassword),
        ], fn (mixed $value): bool => ! is_null($value));

        // "ssl" connects over implicit TLS (smtps), "tls" requires STARTTLS, "none" sends without encryption.
        $smtpOverrides += match ($setting(SettingField::MailEncryption)) {
            'ssl' => ['scheme' => 'smtps'],
            'tls' => ['scheme' => 'smtp', 'require_tls' => true],
            'none' => ['scheme' => 'smtp', 'auto_tls' => false],
            default => [],
        };

        foreach ($smtpOverrides as $key => $value) {
            config(["mail.mailers.smtp.{$key}" => $value]);
        }

        if (! is_null($fromAddress = $setting(SettingField::MailFromAddress))) {
            config(['mail.from.address' => $fromAddress]);
        }

        if (! is_null($fromName = $setting(SettingField::MailFromName))) {
            config(['mail.from.name' => $fromName]);
        }
    }

    /**
     * Let the super admin pass every authorization check, even for permissions added after the role was seeded.
     */
    protected function configureAuthorization(): void
    {
        Gate::before(fn (User $user): ?bool => $user->hasRole(SystemRole::SuperAdmin->value) ? true : null);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Configure the default document head metadata.
     */
    protected function configureHead(): void
    {
        Head::defaults(fn (HeadBuilder $head): HeadBuilder => $head
            ->title(config('app.name'), suffix: ' - '.config('app.name')));
    }
}
