@props([
    'label' => null,
    'checked' => false,
])

@php
    $checkboxId = $attributes->get('id') ?? $attributes->get('name');
@endphp

<label for="{{ $checkboxId }}" class="inline-flex cursor-pointer items-center gap-3 text-sm text-neutral-900 has-disabled:cursor-not-allowed has-disabled:opacity-50 dark:text-neutral-100">
    <span class="relative inline-flex size-5 shrink-0 items-center justify-center">
        <input
            {{ $attributes->merge([
                'id' => $checkboxId,
                'type' => 'checkbox',
                'class' => 'peer size-5 cursor-pointer appearance-none rounded-md border border-neutral-300 bg-transparent transition-colors checked:border-accent checked:bg-accent focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2 focus-visible:ring-offset-white disabled:cursor-not-allowed dark:border-neutral-600 dark:focus-visible:ring-offset-neutral-900',
            ]) }}
            @checked($checked)
        />
        <x-icon.check stroke-width="3" class="pointer-events-none absolute size-3.5 text-accent-foreground opacity-0 peer-checked:opacity-100" />
    </span>

    @if (! is_null($label))
        <span>{{ $label }}</span>
    @endif
</label>
