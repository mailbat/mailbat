<?php

use App\Concerns\PasswordValidationRules;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Head\Facades\Head;
use Livewire\Component;
use Laravel\Passkeys\Actions\DeletePasskey;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

new class extends Component {
    use PasswordValidationRules;

    public string $current_password = '';
    public string $password = '';
    public string $password_confirmation = '';

    public bool $canManageTwoFactor;

    public bool $twoFactorEnabled;

    public bool $requiresConfirmation;

    #[Locked]
    public bool $canManagePasskeys;

    #[Locked]
    public array $passkeys = [];

    #[Locked]
    public ?int $deletingPasskeyId = null;

    #[Locked]
    public string $deletingPasskeyName = '';

    /**
     * Mount the component.
     */
    public function mount(DisableTwoFactorAuthentication $disableTwoFactorAuthentication): void
    {
        $this->canManageTwoFactor = Features::canManageTwoFactorAuthentication();

        if ($this->canManageTwoFactor) {
            if (Fortify::confirmsTwoFactorAuthentication() && is_null(auth()->user()->two_factor_confirmed_at)) {
                $disableTwoFactorAuthentication(auth()->user());
            }

            $this->twoFactorEnabled = auth()->user()->hasEnabledTwoFactorAuthentication();
            $this->requiresConfirmation = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        $this->canManagePasskeys = Features::canManagePasskeys();

        if ($this->canManagePasskeys) {
            $this->loadPasskeys();
        }

        Head::title(__('account_settings.security.meta.title'));
    }

    /**
     * Update the password for the currently authenticated user.
     */
    public function updatePassword(): void
    {
        try {
            $validated = $this->validate([
                'current_password' => $this->currentPasswordRules(),
                'password' => $this->passwordRules(),
            ]);
        } catch (ValidationException $e) {
            $this->reset('current_password', 'password', 'password_confirmation');

            throw $e;
        }

        Auth::user()->update([
            'password' => $validated['password'],
        ]);

        $this->reset('current_password', 'password', 'password_confirmation');

        Flux::toast(variant: 'success', text: __('account_settings.security.password.updated'));
    }

    /**
     * Load the user's passkeys.
     */
    public function loadPasskeys(): void
    {
        $this->passkeys = auth()->user()->passkeys()
            ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
            ->latest()
            ->get()
            ->map(fn ($passkey) => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'authenticator' => $passkey->authenticator,
                'created_at_diff' => $passkey->created_at->diffForHumans(),
                'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
            ])
            ->toArray();
    }

    /**
     * Show the delete confirmation modal.
     */
    public function confirmDelete(int $passkeyId): void
    {
        $passkey = auth()->user()->passkeys()->findOrFail($passkeyId);

        $this->deletingPasskeyId = $passkey->id;
        $this->deletingPasskeyName = $passkey->name;

        $this->dispatch('open-modal', name: 'delete-passkey');
    }

    /**
     * Delete the passkey.
     */
    public function deletePasskey(DeletePasskey $deletePasskey): void
    {
        if (! $this->deletingPasskeyId) {
            return;
        }

        $passkey = auth()->user()->passkeys()->findOrFail($this->deletingPasskeyId);

        $deletePasskey(auth()->user(), $passkey);

        $this->closeDeleteModal();
        $this->loadPasskeys();
    }

    /**
     * Forget the passkey the delete confirmation was opened for.
     */
    public function closeDeleteModal(): void
    {
        $this->deletingPasskeyId = null;
        $this->deletingPasskeyName = '';
    }

    /**
     * Handle the two-factor authentication enabled event.
     */
    #[On('two-factor-enabled')]
    public function onTwoFactorEnabled(): void
    {
        $this->twoFactorEnabled = true;
    }

    /**
     * Disable two-factor authentication for the user.
     */
    public function disable(DisableTwoFactorAuthentication $disableTwoFactorAuthentication): void
    {
        $disableTwoFactorAuthentication(auth()->user());

        $this->twoFactorEnabled = false;
    }
}; ?>

<x-pages::settings.layout current="security">
    <form wire:submit="updatePassword">
        <x-card icon="lock-closed" :heading="__('account_settings.security.password.heading')" :description="__('account_settings.security.password.description')">
            <div class="grid gap-5 sm:grid-cols-2">
                <div class="space-y-2 sm:col-span-2">
                    <x-input
                        wire:model="current_password"
                        name="current_password"
                        :label="__('account_settings.security.password.current')"
                        required
                        autocomplete="current-password"
                        viewable
                    />

                    @error('current_password')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-input
                        wire:model="password"
                        name="password"
                        :label="__('account_settings.security.password.new')"
                        required
                        autocomplete="new-password"
                        passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                        viewable
                    />

                    @error('password')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-input
                        wire:model="password_confirmation"
                        name="password_confirmation"
                        :label="__('account_settings.security.password.confirmation')"
                        required
                        autocomplete="new-password"
                        passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                        viewable
                    />
                </div>
            </div>

            <x-slot:footer>
                <x-button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="updatePassword" data-test="update-password-button">
                    {{ __('account_settings.security.password.save') }}
                </x-button>
            </x-slot:footer>
        </x-card>
    </form>

    @if ($canManageTwoFactor)
        <x-card icon="shield-check" :heading="__('account_settings.security.two_factor.heading')" :description="__('account_settings.security.two_factor.description')" data-test="two-factor-card">
            <x-slot:actions>
                @if ($twoFactorEnabled)
                    <x-badge color="green">{{ __('account_settings.security.two_factor.enabled') }}</x-badge>
                @else
                    <x-badge>{{ __('account_settings.security.two_factor.disabled') }}</x-badge>
                @endif
            </x-slot:actions>

            <div class="flex flex-col gap-4 text-sm text-neutral-600 dark:text-neutral-400" wire:cloak>
                @if ($twoFactorEnabled)
                    <p>{{ __('account_settings.security.two_factor.enabled_help') }}</p>

                    <div>
                        <x-button variant="danger" wire:click="disable" wire:loading.attr="disabled" wire:target="disable">
                            {{ __('account_settings.security.two_factor.disable') }}
                        </x-button>
                    </div>

                    <livewire:pages::settings.two-factor.recovery-codes :$requiresConfirmation />
                @else
                    <p>{{ __('account_settings.security.two_factor.disabled_help') }}</p>

                    <div>
                        <x-button
                            variant="primary"
                            icon="shield-check"
                            x-on:click="$dispatch('open-modal', 'two-factor-setup')"
                            wire:click="$dispatch('start-two-factor-setup')"
                            data-test="enable-two-factor-button"
                        >
                            {{ __('account_settings.security.two_factor.enable') }}
                        </x-button>
                    </div>
                @endif
            </div>
        </x-card>

        {{-- Stays mounted when 2FA turns on, so the modal can still close itself. --}}
        <livewire:pages::settings.two-factor-setup-modal :requires-confirmation="$requiresConfirmation" />
    @endif

    @if ($canManagePasskeys)
        <x-card icon="key" :heading="__('account_settings.security.passkeys.heading')" :description="__('account_settings.security.passkeys.description')" data-test="passkeys-card">
            <div class="flex flex-col gap-5" wire:cloak>
                <div class="overflow-hidden rounded-lg border border-neutral-200 dark:border-neutral-800">
                    @forelse ($passkeys as $passkey)
                        <div wire:key="passkey-{{ $passkey['id'] }}" class="flex items-center justify-between gap-4 border-b border-neutral-200 p-4 last:border-b-0 dark:border-neutral-800">
                            <div class="flex min-w-0 items-center gap-4">
                                <span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-neutral-100 text-neutral-500 dark:bg-white/5 dark:text-neutral-400">
                                    <x-icon.key class="size-5" />
                                </span>

                                <div class="min-w-0 space-y-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="truncate text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ $passkey['name'] }}</p>

                                        @if ($passkey['authenticator'])
                                            <x-badge>{{ $passkey['authenticator'] }}</x-badge>
                                        @endif
                                    </div>

                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                        {{ __('account_settings.security.passkeys.added', ['time' => $passkey['created_at_diff']]) }}

                                        @if ($passkey['last_used_at_diff'])
                                            <span class="mx-1 opacity-50">/</span>
                                            {{ __('account_settings.security.passkeys.last_used', ['time' => $passkey['last_used_at_diff']]) }}
                                        @endif
                                    </p>
                                </div>
                            </div>

                            <x-button
                                variant="ghost"
                                size="sm"
                                icon="trash"
                                wire:click="confirmDelete({{ $passkey['id'] }})"
                                class="shrink-0 text-red-600 hover:bg-red-50 hover:text-red-700 dark:text-red-400 dark:hover:bg-red-500/10"
                                :aria-label="__('account_settings.security.passkeys.delete')"
                            />
                        </div>
                    @empty
                        <div class="p-8 text-center">
                            <span class="mx-auto mb-4 flex size-12 items-center justify-center rounded-xl bg-neutral-100 text-neutral-400 dark:bg-white/5 dark:text-neutral-500">
                                <x-icon.key class="size-6" />
                            </span>

                            <p class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('account_settings.security.passkeys.empty') }}</p>
                            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('account_settings.security.passkeys.empty_help') }}</p>
                        </div>
                    @endforelse
                </div>

                <x-passkey-registration />
            </div>
        </x-card>

        <x-modal.confirm
            name="delete-passkey"
            action="deletePasskey"
            :heading="__('account_settings.security.passkeys.confirm_heading')"
            :confirm-label="__('account_settings.security.passkeys.delete')"
        >
            {{ __('account_settings.security.passkeys.confirm_body', ['name' => $deletingPasskeyName]) }}
        </x-modal.confirm>
    @endif
</x-pages::settings.layout>
