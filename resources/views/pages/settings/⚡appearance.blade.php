<?php

use App\Enums\Locale;
use Illuminate\Support\Facades\Auth;
use Laravel\Head\Facades\Head;
use Livewire\Component;

new class extends Component {
    public function mount(): void
    {
        Head::title(__('account_settings.appearance.meta.title'));
    }

    /**
     * Store the language the signed-in user chose, and reload the page so it opens in that language.
     */
    public function setLocale(string $locale): void
    {
        $locale = Locale::tryFrom($locale);

        if (is_null($locale)) {
            return;
        }

        Auth::user()->forceFill(['locale' => $locale->value])->save();

        $this->redirectRoute('appearance.edit');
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

    <x-card icon="flag" :heading="__('account_settings.language.heading')" :description="__('account_settings.language.description')" data-test="language-card">
        <div
            role="radiogroup"
            aria-label="{{ __('account_settings.language.heading') }}"
            class="inline-flex flex-wrap gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-white/5"
        >
            @foreach (Locale::cases() as $locale)
                @php($isCurrent = app()->getLocale() === $locale->value)

                <button
                    type="button"
                    role="radio"
                    aria-checked="{{ $isCurrent ? 'true' : 'false' }}"
                    wire:key="locale-{{ $locale->value }}"
                    wire:click="setLocale('{{ $locale->value }}')"
                    lang="{{ $locale->value }}"
                    data-test="locale-{{ $locale->value }}"
                    @class([
                        'inline-flex cursor-pointer items-center gap-2 rounded-md px-4 py-2 text-sm font-medium transition-colors focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent',
                        'bg-white text-accent-content shadow-xs dark:bg-white/10' => $isCurrent,
                        'text-neutral-600 hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100' => ! $isCurrent,
                    ])
                >
                    {{ $locale->label() }}
                </button>
            @endforeach
        </div>
    </x-card>
</x-pages::settings.layout>
