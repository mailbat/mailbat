<x-layouts::auth :title="__('Log in')">
    <div class="flex flex-col gap-6">

        <div class="flex w-full flex-col text-center">
            <flux:heading size="xl" level="1">{{ __('login.title') }}</flux:heading>
            <flux:subheading>{{ __('login.description') }}</flux:subheading>
        </div>

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <x-passkey-verify />

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-6">
            @csrf

            <!-- Email Address -->
            <x-input
                name="email"
                :label="__('login.email_address')"
                :value="old('email')"
                type="email"
                icon="envelope"
                required
                autofocus
                autocomplete="email"
                placeholder="email@example.com"
            />

            <!-- Password -->
            <x-input
                name="password"
                :label="__('login.password')"
                type="password"
                icon="lock-closed"
                required
                autocomplete="current-password"
                :placeholder="__('login.password')"
                viewable
            />
            <!-- Remember Me -->
            <x-checkbox
                name="remember"
                :label="__('login.remember_me')"
                :checked="old('remember')"
            />

            <div class="flex items-center justify-end">
                <x-button
                    variant="primary"
                    type="submit"
                    class="w-full"
                    data-test="login-button"
                >
                    {{ __('login.login') }}
                </x-button>
            </div>
        </form>

        @if (Route::has('password.request'))
            <div class="space-x-1 text-sm text-center rtl:space-x-reverse text-zinc-600 dark:text-zinc-400">
                <x-link :href="route('password.request')" wire:navigate>
                    {{ __('login.forgot_password') }}
                </x-link>
            </div>
        @endif
    </div>
</x-layouts::auth>
