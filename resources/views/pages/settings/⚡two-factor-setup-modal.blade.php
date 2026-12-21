<?php

use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Validate;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public bool $requiresConfirmation;

    #[Locked]
    public string $qrCodeSvg = '';

    #[Locked]
    public string $manualSetupKey = '';

    public bool $showVerificationStep = false;

    #[Validate('required|string|size:6', onUpdate: false)]
    public string $code = '';

    /**
     * Mount the component.
     */
    public function mount(bool $requiresConfirmation): void
    {
        $this->requiresConfirmation = $requiresConfirmation;
    }

    #[On('start-two-factor-setup')]
    public function startTwoFactorSetup(): void
    {
        if (auth()->user()->hasEnabledTwoFactorAuthentication()) {
            $this->dispatch('two-factor-enabled');

            return;
        }

        $enableTwoFactorAuthentication = app(EnableTwoFactorAuthentication::class);
        $enableTwoFactorAuthentication(auth()->user());

        $this->loadSetupData();
    }

    /**
     * Load the two-factor authentication setup data for the user.
     */
    private function loadSetupData(): void
    {
        $user = auth()->user()?->fresh();

        try {
            if (! $user || ! $user->two_factor_secret) {
                throw new Exception('Two-factor setup secret is not available.');
            }

            $this->qrCodeSvg = $user->twoFactorQrCodeSvg();
            $this->manualSetupKey = decrypt($user->two_factor_secret);
        } catch (Exception) {
            $this->addError('setupData', __('account_settings.security.two_factor.setup.failed'));

            $this->reset('qrCodeSvg', 'manualSetupKey');
        }
    }

    /**
     * Show the two-factor verification step if necessary.
     */
    public function showVerificationIfNecessary(): void
    {
        if ($this->requiresConfirmation) {
            $this->showVerificationStep = true;

            $this->resetErrorBag();

            return;
        }

        $this->closeModal();
        $this->dispatch('close-modal', name: 'two-factor-setup');
        $this->dispatch('two-factor-enabled');
    }

    /**
     * Confirm two-factor authentication for the user.
     */
    public function confirmTwoFactor(ConfirmTwoFactorAuthentication $confirmTwoFactorAuthentication): void
    {
        $this->validate();

        $confirmTwoFactorAuthentication(auth()->user(), $this->code);

        $this->closeModal();

        $this->dispatch('close-modal', name: 'two-factor-setup');
        $this->dispatch('two-factor-enabled');
    }

    /**
     * Reset two-factor verification state.
     */
    public function resetVerification(): void
    {
        $this->reset('code', 'showVerificationStep');

        $this->resetErrorBag();
    }

    /**
     * Forget the setup data and the entered code; runs whenever the modal closes.
     */
    public function closeModal(): void
    {
        $this->reset(
            'code',
            'manualSetupKey',
            'qrCodeSvg',
            'showVerificationStep',
        );

        $this->resetErrorBag();
    }
}; ?>

{{-- Opened by the security page together with the "start-two-factor-setup" event; closing it in any way discards the unfinished setup. --}}
<div>
    <x-modal name="two-factor-setup" max-width="max-w-md">
        <div x-init="$watch('isOpen', (isOpen) => isOpen || $wire.closeModal())" class="flex flex-col gap-5">
            <div class="flex flex-col items-center gap-3 text-center">
                <span class="flex size-12 items-center justify-center rounded-full bg-accent/15 text-accent-content">
                    <x-icon.qr-code class="size-6" />
                </span>

                <div>
                    <h2 class="text-base font-semibold text-neutral-900 dark:text-neutral-100">
                        {{ $showVerificationStep ? __('account_settings.security.two_factor.setup.verify_heading') : __('account_settings.security.two_factor.setup.heading') }}
                    </h2>
                    <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                        {{ $showVerificationStep ? __('account_settings.security.two_factor.setup.verify_description') : __('account_settings.security.two_factor.setup.description') }}
                    </p>
                </div>
            </div>

            @if ($showVerificationStep)
                <form wire:submit="confirmTwoFactor" class="flex flex-col gap-5">
                    <div class="space-y-2" x-init="$nextTick(() => $el.querySelector('input')?.focus())">
                        <x-input
                            wire:model="code"
                            name="code"
                            id="two-factor-code"
                            :label="__('account_settings.security.two_factor.setup.code')"
                            inputmode="numeric"
                            autocomplete="one-time-code"
                            maxlength="6"
                            placeholder="000000"
                            class="text-center font-mono text-lg tracking-[0.5em]"
                        />

                        @error('code')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="flex gap-3">
                        <x-button class="flex-1" wire:click="resetVerification">
                            {{ __('account_settings.security.two_factor.setup.back') }}
                        </x-button>

                        <x-button
                            type="submit"
                            variant="primary"
                            class="flex-1"
                            x-bind:disabled="$wire.code.length < 6"
                            wire:loading.attr="disabled"
                            wire:target="confirmTwoFactor"
                        >
                            {{ __('account_settings.security.two_factor.setup.confirm') }}
                        </x-button>
                    </div>
                </form>
            @else
                @error('setupData')
                    <div class="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-400">
                        <x-icon.x-circle class="mt-0.5 size-5 shrink-0" />
                        <p>{{ $message }}</p>
                    </div>
                @enderror

                <div class="flex justify-center">
                    <div class="flex size-56 items-center justify-center rounded-xl border border-neutral-200 bg-white p-3 dark:border-neutral-800">
                        @empty($qrCodeSvg)
                            <svg class="size-8 animate-spin text-neutral-400" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4Z"></path>
                            </svg>
                        @else
                            {{-- The QR code stays dark on white in both themes, so every authenticator app can read it. --}}
                            <div role="img" aria-label="{{ __('account_settings.security.two_factor.setup.qr_code') }}" class="[&_svg]:size-full size-full">
                                {!! $qrCodeSvg !!}
                            </div>
                        @endempty
                    </div>
                </div>

                <div class="flex items-center gap-3 text-xs text-neutral-500 dark:text-neutral-400">
                    <span class="h-px flex-1 bg-neutral-200 dark:bg-neutral-800"></span>
                    {{ __('account_settings.security.two_factor.setup.manual') }}
                    <span class="h-px flex-1 bg-neutral-200 dark:bg-neutral-800"></span>
                </div>

                @empty($manualSetupKey)
                    <div class="flex justify-center py-3">
                        <svg class="size-5 animate-spin text-neutral-400" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4Z"></path>
                            </svg>
                    </div>
                @else
                    <div class="flex items-end gap-2" x-data="{ copied: false, setupKey: @js($manualSetupKey) }">
                        <div class="min-w-0 flex-1">
                            <x-input name="setup-key" :label="__('account_settings.security.two_factor.setup.setup_key')" :value="$manualSetupKey" readonly x-on:focus="$el.select()" class="font-mono" />
                        </div>

                        <x-button
                            icon="document-duplicate"
                            x-on:click="navigator.clipboard.writeText(setupKey).then(() => { copied = true; setTimeout(() => copied = false, 1500) })"
                            x-bind:aria-label="copied ? @js(__('account_settings.security.two_factor.setup.copied')) : @js(__('account_settings.security.two_factor.setup.copy'))"
                            aria-label="{{ __('account_settings.security.two_factor.setup.copy') }}"
                        />
                    </div>
                @endempty
            @endif
        </div>

        @unless ($showVerificationStep)
            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>

                <x-button
                    variant="primary"
                    :disabled="$errors->has('setupData') || blank($qrCodeSvg)"
                    wire:click="showVerificationIfNecessary"
                >
                    {{ __('account_settings.security.two_factor.setup.continue') }}
                </x-button>
            </x-slot:footer>
        @endunless
    </x-modal>
</div>
