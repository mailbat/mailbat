{{--
    A key figure: a label, a big number and an optional note under it, with an icon on the side.

    Usage:
    <x-stat-card :label="__('Subscribers')" :value="1234" icon="user-group" :note="__('+12 in the last 30 days')" />

    The value is formatted as a whole number unless it is a string (e.g. "42%"). Pass "href" to make the whole card a link.
--}}
@props([
    'label',
    'value',
    'icon' => null,
    'note' => null,
    'href' => null,
])

@php
    $formattedValue = is_string($value) ? $value : number_format((float) $value, 0, ',', ' ');
@endphp

<x-card {{ $attributes->class(['transition-colors hover:border-accent/40' => $href]) }}>
    <div class="relative flex items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-neutral-500 dark:text-neutral-400">
                @if ($href)
                    <a href="{{ $href }}" wire:navigate class="after:absolute after:inset-0 focus-visible:outline-none">{{ $label }}</a>
                @else
                    {{ $label }}
                @endif
            </p>
            <p class="mt-1 text-2xl font-semibold tabular-nums text-neutral-900 dark:text-neutral-100" data-test="stat-value">{{ $formattedValue }}</p>
            @if (filled($note))
                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ $note }}</p>
            @endif
        </div>

        @if ($icon)
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-accent/10 text-accent-content">
                <x-icon :name="$icon" class="size-5" />
            </span>
        @endif
    </div>
</x-card>
