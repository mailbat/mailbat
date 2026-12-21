<x-layouts::auth :title="__('confirm_password.title')">
    <div class="flex flex-col gap-6">
        <x-auth-header
            :title="__('confirm_password.title')"
            :description="__('confirm_password.description')"
        />

        <x-auth-session-status class="text-center" :status="session('status')" />

        <x-passkey-verify
            options-route="passkey.confirm-options"
            submit-route="passkey.confirm"
            :label="__('confirm_password.confirm_with_passkey')"
            :loading-label="__('confirm_password.confirming')"
            :separator="__('confirm_password.or_confirm_with_password')"
        />

        <form method="POST" action="{{ route('password.confirm.store') }}" class="flex flex-col gap-6">
            @csrf

            <div class="space-y-2">
                <x-input
                    name="password"
                    :label="__('confirm_password.password')"
                    type="password"
                    icon="lock-closed"
                    required
                    autofocus
                    autocomplete="current-password"
                    :placeholder="__('confirm_password.password')"
                    viewable
                />

                @error('password')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>

            <x-button variant="primary" type="submit" class="w-full" data-test="confirm-password-button">
                {{ __('confirm_password.confirm') }}
            </x-button>
        </form>
    </div>
</x-layouts::auth>
