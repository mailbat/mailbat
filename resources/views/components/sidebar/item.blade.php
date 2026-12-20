@props([
    'href' => null,
    'icon' => null,
    'current' => false,
])

@php
    $classes = 'flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2 text-start text-sm font-medium transition-colors focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent';
    $classes .= $current
        ? ' bg-white text-accent-content shadow-xs dark:bg-white/10'
        : ' text-neutral-600 hover:bg-neutral-200/60 hover:text-neutral-900 dark:text-neutral-400 dark:hover:bg-white/5 dark:hover:text-neutral-100';
@endphp

@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $classes]) }} @if ($current) aria-current="page" @endif>
@else
    <button {{ $attributes->merge(['type' => 'button', 'class' => $classes]) }}>
@endif
    @if ($icon)
        <x-icon :name="$icon" class="size-5 shrink-0" />
    @endif

    <span class="truncate">{{ $slot }}</span>
@if ($href)
    </a>
@else
    </button>
@endif
