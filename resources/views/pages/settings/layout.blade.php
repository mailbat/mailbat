{{-- The open tab is passed in: during Livewire updates the request is not the page's route. --}}
@props([
    'current' => 'profile',
])

<div class="flex max-w-4xl flex-col gap-6">
    <div>
        <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('account_settings.heading') }}</h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('account_settings.subheading') }}</p>
    </div>

    <x-tabs :label="__('account_settings.heading')">
        <x-tabs.tab :href="route('profile.edit')" :current="$current === 'profile'" wire:navigate>
            {{ __('account_settings.tabs.profile') }}
        </x-tabs.tab>
        <x-tabs.tab :href="route('security.edit')" :current="$current === 'security'" wire:navigate>
            {{ __('account_settings.tabs.security') }}
        </x-tabs.tab>
        <x-tabs.tab :href="route('appearance.edit')" :current="$current === 'appearance'" wire:navigate>
            {{ __('account_settings.tabs.appearance') }}
        </x-tabs.tab>
        <x-tabs.tab :href="route('ai-apps.edit')" :current="$current === 'ai-apps'" wire:navigate>
            {{ __('account_settings.tabs.ai_apps') }}
        </x-tabs.tab>
    </x-tabs>

    {{ $slot }}
</div>
