@props([
    'variant' => 'outline',
    'size' => 'base',
    'href' => null,
    'icon' => null,
    'iconTrailing' => null,
])

@php
    $isIconOnly = $slot->isEmpty() && ($icon || $iconTrailing);

    $baseClasses = 'inline-flex cursor-pointer items-center justify-center gap-2 rounded-lg font-medium transition-colors focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2 focus-visible:ring-offset-white disabled:pointer-events-none disabled:opacity-50 dark:focus-visible:ring-offset-neutral-900';

    $sizeClasses = match ($size) {
        'sm' => $isIconOnly ? 'p-2 text-xs' : 'px-3 py-2 text-xs',
        'lg' => $isIconOnly ? 'p-3.5 text-base' : 'px-5 py-3.5 text-base',
        default => $isIconOnly ? 'p-3 text-sm' : 'px-4 py-3 text-sm',
    };

    $iconClasses = match ($size) {
        'sm' => 'size-4 shrink-0',
        'lg' => 'size-6 shrink-0',
        default => 'size-5 shrink-0',
    };

    $variantClasses = match ($variant) {
        'primary' => 'bg-accent text-accent-foreground shadow-xs hover:bg-violet-600 dark:hover:bg-violet-400',
        'filled' => 'bg-neutral-100 text-neutral-900 hover:bg-neutral-200 dark:bg-neutral-800 dark:text-neutral-100 dark:hover:bg-neutral-700',
        'danger' => 'bg-red-600 text-white shadow-xs hover:bg-red-700 dark:bg-red-500 dark:hover:bg-red-600',
        'ghost' => 'bg-transparent text-neutral-700 hover:bg-neutral-100 dark:text-neutral-300 dark:hover:bg-neutral-800',
        default => 'border border-neutral-200 bg-transparent text-neutral-900 shadow-xs hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-100 dark:hover:bg-neutral-800',
    };

    $classes = "{$baseClasses} {$sizeClasses} {$variantClasses}";
@endphp

@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $classes]) }}>
@else
    <button {{ $attributes->merge(['type' => 'button', 'class' => $classes]) }}>
@endif
    @if ($icon)
        <x-icon :name="$icon" :class="$iconClasses" />
    @endif

    {{ $slot }}

    @if ($iconTrailing)
        <x-icon :name="$iconTrailing" :class="$iconClasses" />
    @endif
@if ($href)
    </a>
@else
    </button>
@endif
