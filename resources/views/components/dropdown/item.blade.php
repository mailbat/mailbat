@props([
    'href' => null,
    'icon' => null,
    'variant' => 'default',
])

@php
    $classes = 'flex w-full cursor-pointer items-center gap-2 rounded-lg px-3 py-2 text-start text-sm transition-colors focus:outline-hidden';
    $classes .= $variant === 'danger'
        ? ' text-red-600 hover:bg-red-50 focus:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10 dark:focus:bg-red-500/10'
        : ' text-neutral-700 hover:bg-neutral-100 hover:text-neutral-900 focus:bg-neutral-100 focus:text-neutral-900 dark:text-neutral-300 dark:hover:bg-white/5 dark:hover:text-neutral-100 dark:focus:bg-white/5 dark:focus:text-neutral-100';
@endphp

@if ($href)
    <a href="{{ $href }}" role="menuitem" x-on:click="close(false)" {{ $attributes->merge(['class' => $classes]) }}>
@else
    <button role="menuitem" x-on:click="close(false)" {{ $attributes->merge(['type' => 'button', 'class' => $classes]) }}>
@endif
    @if ($icon)
        <x-icon :name="$icon" class="size-4 shrink-0" />
    @endif

    <span class="truncate">{{ $slot }}</span>
@if ($href)
    </a>
@else
    </button>
@endif
