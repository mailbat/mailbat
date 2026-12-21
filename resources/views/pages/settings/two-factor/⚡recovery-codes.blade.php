<?php

use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public array $recoveryCodes = [];

    /**
     * Load the recovery codes so the user can view them.
     */
    public function viewRecoveryCodes(): void
    {
        $this->loadRecoveryCodes();
    }

    /**
     * Generate new recovery codes for the user.
     */
    public function regenerateRecoveryCodes(GenerateNewRecoveryCodes $generateNewRecoveryCodes): void
    {
        $generateNewRecoveryCodes(auth()->user());

        $this->loadRecoveryCodes();
    }

    /**
     * Load the recovery codes for the user.
     */
    private function loadRecoveryCodes(): void
    {
        $user = auth()->user();

        if ($user->hasEnabledTwoFactorAuthentication() && $user->two_factor_recovery_codes) {
            try {
                $this->recoveryCodes = json_decode(decrypt($user->two_factor_recovery_codes), true);
            } catch (Exception) {
                $this->addError('recoveryCodes', __('account_settings.security.two_factor.recovery_codes.failed'));

                $this->recoveryCodes = [];
            }
        }
    }
}; ?>

<div class="flex flex-col gap-4 border-t border-neutral-200 pt-5 dark:border-neutral-800" x-data="{ showRecoveryCodes: false }" wire:cloak>
    <div>
        <h3 class="flex items-center gap-2 text-sm font-semibold text-neutral-900 dark:text-neutral-100">
            <x-icon.lock-closed class="size-4 shrink-0 text-neutral-500 dark:text-neutral-400" />
            {{ __('account_settings.security.two_factor.recovery_codes.heading') }}
        </h3>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('account_settings.security.two_factor.recovery_codes.description') }}</p>
    </div>

    <div class="flex flex-wrap gap-2">
        <x-button
            x-show="! showRecoveryCodes"
            icon="eye"
            wire:click="viewRecoveryCodes"
            x-on:click="showRecoveryCodes = true"
            aria-controls="recovery-codes-section"
            aria-expanded="false"
        >
            {{ __('account_settings.security.two_factor.recovery_codes.show') }}
        </x-button>

        <x-button
            x-show="showRecoveryCodes"
            style="display: none"
            icon="eye-slash"
            x-on:click="showRecoveryCodes = false"
            aria-controls="recovery-codes-section"
            aria-expanded="true"
        >
            {{ __('account_settings.security.two_factor.recovery_codes.hide') }}
        </x-button>

        @if (filled($recoveryCodes))
            <x-button
                x-show="showRecoveryCodes"
                variant="ghost"
                icon="arrow-path"
                wire:click="regenerateRecoveryCodes"
                wire:loading.attr="disabled"
                wire:target="regenerateRecoveryCodes"
            >
                {{ __('account_settings.security.two_factor.recovery_codes.regenerate') }}
            </x-button>
        @endif
    </div>

    <div x-show="showRecoveryCodes" style="display: none" x-transition id="recovery-codes-section" class="flex flex-col gap-3">
        @error('recoveryCodes')
            <div class="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-400">
                <x-icon.x-circle class="mt-0.5 size-5 shrink-0" />
                <p>{{ $message }}</p>
            </div>
        @enderror

        @if (filled($recoveryCodes))
            <ul
                class="grid gap-x-6 gap-y-1 rounded-lg border border-neutral-200 bg-neutral-50 p-4 font-mono text-sm text-neutral-900 select-text sm:grid-cols-2 dark:border-neutral-800 dark:bg-white/5 dark:text-neutral-100"
                aria-label="{{ __('account_settings.security.two_factor.recovery_codes.list') }}"
                wire:loading.class="animate-pulse opacity-50"
                wire:target="regenerateRecoveryCodes"
            >
                @foreach ($recoveryCodes as $code)
                    <li wire:key="recovery-code-{{ $loop->index }}">{{ $code }}</li>
                @endforeach
            </ul>

            <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('account_settings.security.two_factor.recovery_codes.help') }}</p>
        @endif
    </div>
</div>
