<?php

namespace App\Providers;

use App\Actions\MediaStorage;
use App\Actions\NotifyAdminsOfFailure;
use App\Actions\ResolveClientMetadataDocument;
use App\Actions\TrackBackgroundProcesses;
use App\Enums\SettingField;
use App\Enums\SystemRole;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem as Files;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\DynamicComponent;
use Laravel\Head\Facades\Head;
use Laravel\Head\HeadBuilder;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->registerBladeCompiler();

        Passport::$deviceCodeGrantEnabled = false;
    }

    /**
     * Register the framework's Blade compiler with one change: a compiled path remembered under another cache path is
     * worked out again.
     *
     * Blaze renders folded components with the cache path of the compiler switched to a temporary folder, but it does
     * not restore the compiled paths the compiler remembers since Laravel 13.50. A component first reached while
     * folding would then keep its temporary compiled file, which defines the folded variant of its function, and a page
     * rendering the component later fails with a call to an undefined function.
     */
    protected function registerBladeCompiler(): void
    {
        $this->app->singleton('blade.compiler', function (Application $app): BladeCompiler {
            $blade = new class($app->make(Files::class), config('view.compiled'), config('view.relative_hash', false) ? $app->basePath() : '', config('view.cache', true), config('view.compiled_extension', 'php'), config('view.check_cache_timestamps', true)) extends BladeCompiler
            {
                /**
                 * Get the path to the compiled version of a view, within the current cache path.
                 *
                 * @param  string  $path
                 * @return string
                 */
                public function getCompiledPath($path)
                {
                    $compiledPath = parent::getCompiledPath($path);

                    if (dirname($compiledPath) === rtrim($this->cachePath, '\/')) {
                        return $compiledPath;
                    }

                    unset($this->compiledPaths[(string) $path]);

                    return parent::getCompiledPath($path);
                }
            };

            $blade->component('dynamic-component', DynamicComponent::class);

            return $blade;
        });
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
        $this->configureRateLimiting();
        $this->configureFailureAlerts();
        $this->configureHeartbeat();
        $this->configureMediaStorage();
        $this->configurePassport();
    }

    protected function configurePassport(): void
    {
        Passport::authorizationView('mcp.authorize');
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));
        Passport::resolveClientsUsing(fn (string $clientId, ?Client $stored): ?Client => app(ResolveClientMetadataDocument::class)($clientId, $stored));
    }

    /**
     * The disk of the image library in the S3-compatible storage, configured on the System settings page.
     */
    protected function configureMediaStorage(): void
    {
        Storage::extend(MediaStorage::DRIVER, fn (): Filesystem => Storage::createS3Driver(MediaStorage::diskConfig()));
    }

    /**
     * Let every loop of a queue worker leave its time, so the pages can warn when no worker runs (see
     * TrackBackgroundProcesses).
     */
    protected function configureHeartbeat(): void
    {
        Queue::looping(fn () => app(TrackBackgroundProcesses::class)->recordWorker());
    }

    /**
     * Email the super admins when a queue job fails (see NotifyAdminsOfFailure for the throttling).
     */
    protected function configureFailureAlerts(): void
    {
        Event::listen(JobFailed::class, fn (JobFailed $event) => app(NotifyAdminsOfFailure::class)(
            $event->exception,
            $event->job->resolveName(),
        ));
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

        // The envelope sender: the mail servers send their bounces here, e.g. to the bounce mailbox.
        if (is_string($returnPath = Setting::getValue(SettingField::BouncesReturnPath->value)) && $returnPath !== '') {
            config(['mail.return_path' => ['address' => $returnPath]]);
        }
    }

    /**
     * Limit the public subscription forms against bots: a few submissions a minute per visitor and form, and some
     * more an hour per visitor across every form.
     */
    protected function configureRateLimiting(): void
    {
        // A token has its own allowance; a request with a missing or wrong token is counted by address.
        // The OAuth metadata and the client registration of the MCP server. Claude and ChatGPT call them from their own
        // servers, so the users of an installation share a few addresses: the metadata is cheap, a registration is not.
        RateLimiter::for('mcp-oauth', fn (Request $request): Limit => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('mcp-registration', fn (Request $request): Limit => Limit::perMinute(10)->by($request->ip()));

        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute(120)->by($request->bearerToken() ? 'token|'.hash('sha256', $request->bearerToken()) : 'ip|'.$request->ip()));

        RateLimiter::for('subscription-forms', fn (Request $request): array => [
            // The limiter runs before route model binding, so the route parameter is still the form's uuid.
            Limit::perMinute(5)->by('minute|'.$request->ip().'|'.$request->route()?->originalParameter('subscriptionForm')),
            Limit::perHour(30)->by('hour|'.$request->ip()),
        ]);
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
