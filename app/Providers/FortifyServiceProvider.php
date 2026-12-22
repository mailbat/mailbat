<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Laravel\Fortify\Fortify;
use Laravel\Head\Facades\Head;
use Livewire\Livewire;

class FortifyServiceProvider extends ServiceProvider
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
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configurePasswordConfirmation();
    }

    /**
     * Require a recent password confirmation for Livewire requests from pages that require one.
     */
    private function configurePasswordConfirmation(): void
    {
        Livewire::addPersistentMiddleware([
            RequirePassword::class,
        ]);
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView($this->authView('pages::auth.login', 'login.title'));
        Fortify::verifyEmailView($this->authView('pages::auth.verify-email', 'Email verification'));
        Fortify::twoFactorChallengeView($this->authView('pages::auth.two-factor-challenge', 'Two-factor authentication'));
        Fortify::confirmPasswordView($this->authView('pages::auth.confirm-password', 'confirm_password.title'));
        Fortify::resetPasswordView($this->authView('pages::auth.reset-password', 'Reset password'));
        Fortify::requestPasswordResetLinkView($this->authView('pages::auth.forgot-password', 'Forgot password'));
    }

    /**
     * Build a Fortify view callback that sets the page title before rendering the view.
     *
     * @param  view-string  $view
     */
    private function authView(string $view, string $titleKey): Closure
    {
        return function () use ($view, $titleKey): View {
            Head::title(__($titleKey));

            return view($view);
        };
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $credentialId = $request->input('credential.id');

            return Limit::perMinute(10)->by(
                ($credentialId ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
