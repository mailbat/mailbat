{{--
    Usage:
    <x-select name="encryption" wire:model="encryption" :label="__('Encryption')" :options="['tls' => 'TLS', 'ssl' => 'SSL']" />
--}}
@props([
    'label' => null,
    'options' => [],
    'placeholder' => null,
])

@php
    $selectId = $attributes->get('id') ?? $attributes->get('name');
@endphp

<div class="space-y-2">
    @if (! is_null($label))
        <label for="{{ $selectId }}" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">
            {{ $label }}
        </label>
    @endif

    <div class="relative">
        <select
            {{ $attributes->merge([
                'id' => $selectId,
                'class' => 'w-full cursor-pointer appearance-none rounded-lg border border-neutral-200 bg-transparent py-3 ps-4 pe-11 text-sm text-neutral-900 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden disabled:cursor-not-allowed disabled:opacity-50 dark:border-neutral-700 dark:text-neutral-100 dark:[color-scheme:dark]',
            ]) }}
        >
            @if (! is_null($placeholder))
                <option value="">{{ $placeholder }}</option>
            @endif

            @foreach ($options as $value => $optionLabel)
                <option value="{{ $value }}">{{ $optionLabel }}</option>
            @endforeach
        </select>

        <x-icon.chevron-down class="pointer-events-none absolute inset-y-0 end-3.5 my-auto size-4 text-neutral-400 dark:text-neutral-500" />
    </div>
</div>
