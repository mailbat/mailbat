<?php

use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    use ProfileValidationRules;

    public string $name = '';
    public string $email = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;

        Head::title(__('account_settings.profile.meta.title'));
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        if (config('fortify.lowercase_usernames')) {
            $this->email = Str::lower($this->email);
        }

        $validated = $this->validate($this->profileRules($user->id));

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        Flux::toast(variant: 'success', text: __('account_settings.profile.updated'));
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && ! Auth::user()->hasVerifiedEmail();
    }

    #[Computed]
    public function showDeleteUser(): bool
    {
        return ! Auth::user() instanceof MustVerifyEmail
            || (Auth::user() instanceof MustVerifyEmail && Auth::user()->hasVerifiedEmail());
    }
}; ?>

<x-pages::settings.layout current="profile">
    <form wire:submit="updateProfileInformation">
        <x-card icon="user" :heading="__('account_settings.profile.heading')" :description="__('account_settings.profile.description')">
            <div class="grid gap-5 sm:grid-cols-2">
                <div class="space-y-2">
                    <x-input wire:model="name" name="name" :label="__('account_settings.profile.name')" type="text" required autofocus autocomplete="name" />

                    @error('name')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-input wire:model="email" name="email" :label="__('account_settings.profile.email')" type="email" required autocomplete="email" />

                    @error('email')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            @if ($this->hasUnverifiedEmail)
                <div class="mt-5 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
                    <x-icon.exclamation-triangle class="mt-0.5 size-5 shrink-0" />

                    <div class="space-y-1">
                        <p>
                            {{ __('account_settings.profile.unverified') }}

                            <button type="button" class="cursor-pointer font-medium underline underline-offset-2 hover:no-underline" wire:click="resendVerificationNotification">
                                {{ __('account_settings.profile.resend_verification') }}
                            </button>
                        </p>

                        @if (session('status') === 'verification-link-sent')
                            <p class="font-medium text-green-700 dark:text-green-400">{{ __('account_settings.profile.verification_sent') }}</p>
                        @endif
                    </div>
                </div>
            @endif

            <x-slot:footer>
                <x-button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="updateProfileInformation" data-test="update-profile-button">
                    {{ __('account_settings.profile.save') }}
                </x-button>
            </x-slot:footer>
        </x-card>
    </form>

    @if ($this->showDeleteUser)
        <livewire:pages::settings.delete-user-form />
    @endif
</x-pages::settings.layout>
