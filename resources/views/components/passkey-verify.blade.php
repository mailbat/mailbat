@props([
    'optionsRoute' => 'passkey.login-options',
    'submitRoute' => 'passkey.login',
    'label' => __('login.sign_in_with_a_passkey'),
    'loadingLabel' => __('login.authenticating'),
    'separator' => __('login.or_continue_with_email'),
])

@assets
@vite('resources/js/passkeys.js')
@endassets

<div
    x-data="{
        supported: false,
        loading: false,
        error: null,
        updateSupport() {
            this.supported = Boolean(window.Passkeys?.isSupported());
        },
        init() {
            this.updateSupport();

            window.addEventListener('passkeys:ready', () => this.updateSupport(), { once: true });
        },
        async verify() {
            this.loading = true;
            this.error = null;
            try {
                const response = await window.Passkeys.verify({
                    routes: {
                        options: '{{ route($optionsRoute) }}',
                        submit: '{{ route($submitRoute) }}',
                    },
                });
                Livewire.navigate(response.redirect || '/dashboard');
            } catch (e) {
                if (e.constructor?.name !== 'UserCancelledError') {
                    this.error = e.message;
                }
            } finally {
                this.loading = false;
            }
        },
    }"
>
    <template x-if="supported">
        <div>
            <div class="grid gap-2">
                <x-button icon="finger-print" class="w-full" x-on:click="verify()" x-bind:disabled="loading">
                    <span x-show="!loading">{{ $label }}</span>
                    <span x-show="loading" x-cloak>{{ $loadingLabel }}</span>
                </x-button>

                <p x-show="error" x-text="error" x-cloak class="text-center text-sm text-red-600 dark:text-red-400"></p>
            </div>

            <div class="my-6 flex items-center gap-3 text-xs text-neutral-500 uppercase dark:text-neutral-400">
                <span class="h-px flex-1 bg-neutral-200 dark:bg-neutral-800"></span>
                {{ $separator }}
                <span class="h-px flex-1 bg-neutral-200 dark:bg-neutral-800"></span>
            </div>
        </div>
    </template>
</div>
