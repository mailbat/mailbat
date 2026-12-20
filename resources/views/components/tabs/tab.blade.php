@props([
    'current' => false,
    'href' => null,
])

@php
    $classes = 'shrink-0 cursor-pointer border-b-2 px-4 py-2.5 text-sm font-medium whitespace-nowrap transition-colors focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-inset';
    $classes .= $current
        ? ' border-accent text-accent-content'
        : ' border-transparent text-neutral-500 hover:border-neutral-300 hover:text-neutral-900 dark:text-neutral-400 dark:hover:border-neutral-600 dark:hover:text-neutral-100';
@endphp

@if ($href)
    <a href="{{ $href }}" role="tab" aria-selected="{{ $current ? 'true' : 'false' }}" {{ $attributes->merge(['class' => $classes]) }}>
@else
    <button role="tab" aria-selected="{{ $current ? 'true' : 'false' }}" {{ $attributes->merge(['type' => 'button', 'class' => $classes]) }}>
@endif
    {{ $slot }}
@if ($href)
    </a>
@else
    </button>
@endif
