@props([
    'label' => null,
    'viewable' => false,
    'icon' => null,
    'iconTrailing' => null,
])

@php
    $inputId = $attributes->get('id') ?? $attributes->get('name');

    // The password toggle takes the trailing slot, so a trailing icon is only shown without it.
    $showsTrailingIcon = $iconTrailing && ! $viewable;

    $inputClasses = 'w-full rounded-lg border border-neutral-200 bg-transparent py-3 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden disabled:cursor-not-allowed disabled:opacity-50 dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600';
    $inputClasses .= $icon ? ' ps-11' : ' ps-4';
    $inputClasses .= ($viewable || $showsTrailingIcon) ? ' pe-11' : ' pe-4';

    $iconClasses = 'pointer-events-none absolute inset-y-0 my-auto size-5 text-neutral-400 dark:text-neutral-500';
@endphp

<div class="space-y-2">
    @if(!is_null($label))
        <label for="{{ $inputId }}" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">
            {{ $label }}
        </label>
    @endif

    <div class="relative" @if ($viewable) x-data="{ isPasswordVisible: false }" @endif>
        @if ($icon)
            <x-icon :name="$icon" class="{{ $iconClasses }} start-3.5" />
        @endif

        <input
            {{ $attributes->merge([
                'id' => $inputId,
                'type' => $viewable ? 'password' : 'text',
                'class' => $inputClasses,
            ]) }}
            @if ($viewable) x-bind:type="isPasswordVisible ? 'text' : 'password'" @endif
        />

        @if ($showsTrailingIcon)
            <x-icon :name="$iconTrailing" class="{{ $iconClasses }} end-3.5" />
        @endif

        @if ($viewable)
            <button
                type="button"
                class="absolute inset-y-0 end-0 flex cursor-pointer items-center rounded-e-lg px-3 text-neutral-400 transition-colors hover:text-neutral-600 focus-visible:text-accent focus-visible:outline-hidden dark:text-neutral-500 dark:hover:text-neutral-300"
                x-on:click="isPasswordVisible = ! isPasswordVisible"
                x-bind:aria-label="isPasswordVisible ? @js(__('Hide password')) : @js(__('Show password'))"
                x-bind:aria-pressed="isPasswordVisible.toString()"
                aria-label="{{ __('Show password') }}"
                aria-controls="{{ $inputId }}"
            >
                <x-icon.eye x-show="! isPasswordVisible" />
                <x-icon.eye-slash x-show="isPasswordVisible" style="display: none" />
            </button>
        @endif
    </div>
</div>
