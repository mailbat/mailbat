@props([
    'key' => null,
])

<tr
    {{ $attributes->merge(['class' => 'transition-colors hover:bg-neutral-50 dark:hover:bg-white/[0.03]']) }}
    @if (! is_null($key)) wire:key="{{ $key }}" @endif
>
    {{ $slot }}
</tr>
