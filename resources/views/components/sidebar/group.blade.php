@props([
    'heading' => null,
])

<div {{ $attributes->merge(['class' => 'space-y-1']) }}>
    @if (! is_null($heading))
        <div class="px-3 pb-1 text-xs font-medium text-neutral-500 dark:text-neutral-400">
            {{ $heading }}
        </div>
    @endif

    {{ $slot }}
</div>
