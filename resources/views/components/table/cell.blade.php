@props([
    'align' => 'start',
    'variant' => 'default',
])

@php
    $alignmentClasses = match ($align) {
        'center' => 'text-center',
        'end' => 'text-end',
        default => 'text-start',
    };

    $variantClasses = $variant === 'strong'
        ? 'font-medium text-neutral-900 dark:text-neutral-100'
        : 'text-neutral-600 dark:text-neutral-400';
@endphp

<td {{ $attributes->merge(['class' => "px-4 py-3 whitespace-nowrap {$alignmentClasses} {$variantClasses}"]) }}>
    {{ $slot }}
</td>
