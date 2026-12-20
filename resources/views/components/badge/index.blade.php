{{--
    Usage: <x-badge color="green">Subscribed</x-badge>
    Colors: neutral (default), green, amber, red, accent.
--}}
@props([
    'color' => 'neutral',
])

@php
    $colorClasses = match ($color) {
        'green' => 'bg-green-100 text-green-700 dark:bg-green-500/15 dark:text-green-400',
        'amber' => 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-400',
        'red' => 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-400',
        'accent' => 'bg-accent/15 text-accent-content',
        default => 'bg-neutral-100 text-neutral-700 dark:bg-white/10 dark:text-neutral-300',
    };
@endphp

<span {{ $attributes->merge(['class' => "inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium whitespace-nowrap {$colorClasses}"]) }}>
    {{ $slot }}
</span>
