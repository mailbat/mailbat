{{--
    Usage:
    <form wire:submit="save">
        <x-card icon="envelope" :heading="__('Mail')" :description="__('SMTP server details.')">
            <x-slot:actions>
                <x-button size="sm" variant="ghost">Select all</x-button>
            </x-slot:actions>

            ...fields...

            <x-slot:footer>
                <x-button type="submit" variant="primary">Save</x-button>
            </x-slot:footer>
        </x-card>
    </form>

    Pass "flush" to drop the body padding, e.g. for a divided list that runs to the edges.
--}}
@props([
    'heading' => null,
    'description' => null,
    'icon' => null,
    'flush' => false,
])

@php
    $hasHeader = ! is_null($heading) || ! is_null($description) || isset($actions);
@endphp

<section {{ $attributes->merge(['class' => 'overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-xs dark:border-neutral-800 dark:bg-neutral-950/40']) }}>
    @if ($hasHeader)
        <header class="flex items-start justify-between gap-4 border-b border-neutral-200 px-5 py-4 dark:border-neutral-800">
            <div class="min-w-0">
                @if (! is_null($heading))
                    <h2 class="flex items-center gap-2 text-sm font-semibold text-neutral-900 dark:text-neutral-100">
                        @if ($icon)
                            <x-icon :name="$icon" class="size-4 shrink-0 text-neutral-500 dark:text-neutral-400" />
                        @endif

                        {{ $heading }}
                    </h2>
                @endif

                @if (! is_null($description))
                    <p @class(['text-sm text-neutral-500 dark:text-neutral-400', 'mt-1' => ! is_null($heading)])>{{ $description }}</p>
                @endif
            </div>

            @isset($actions)
                <div {{ $actions->attributes->class('flex shrink-0 items-center gap-2') }}>
                    {{ $actions }}
                </div>
            @endisset
        </header>
    @endif

    <div @class(['p-5' => ! $flush])>
        {{ $slot }}
    </div>

    @isset($footer)
        <footer {{ $footer->attributes->class('flex items-center justify-end gap-3 border-t border-neutral-200 bg-neutral-50 px-5 py-3 dark:border-neutral-800 dark:bg-white/[0.02]') }}>
            {{ $footer }}
        </footer>
    @endisset
</section>
