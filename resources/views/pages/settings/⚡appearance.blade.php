<?php

use Laravel\Head\Facades\Head;
use Livewire\Component;

new class extends Component {
    public function mount(): void
    {
        Head::title(__('account_settings.appearance.meta.title'));
    }
}; ?>

<x-pages::settings.layout current="appearance">
    <x-card icon="computer-desktop" :heading="__('account_settings.appearance.heading')" :description="__('account_settings.appearance.description')">
        {{-- The choice is stored in the browser by Flux, which also applies it to the page. --}}
        <div
            x-data
            role="radiogroup"
            aria-label="{{ __('account_settings.appearance.heading') }}"
            class="inline-flex flex-wrap gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-white/5"
        >
            @foreach (['light' => 'sun', 'dark' => 'moon', 'system' => 'computer-desktop'] as $appearance => $icon)
                <button
                    type="button"
                    role="radio"
                    x-on:click="$flux.appearance = @js($appearance)"
                    x-bind:aria-checked="($flux.appearance === @js($appearance)).toString()"
                    x-bind:class="$flux.appearance === @js($appearance)
                        ? 'bg-white text-accent-content shadow-xs dark:bg-white/10'
                        : 'text-neutral-600 hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100'"
                    class="inline-flex cursor-pointer items-center gap-2 rounded-md px-4 py-2 text-sm font-medium transition-colors focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent"
                >
                    <x-icon :name="$icon" class="size-4 shrink-0" />
                    {{ __("account_settings.appearance.{$appearance}") }}
                </button>
            @endforeach
        </div>
    </x-card>
</x-pages::settings.layout>
