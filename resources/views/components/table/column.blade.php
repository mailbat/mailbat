{{--
    A sortable column renders its label as a button; every attribute except the classes (e.g. wire:click) goes on that button.
--}}
@props([
    'sortable' => false,
    'sorted' => false,
    'direction' => 'asc',
    'align' => 'start',
])

@php
    $alignmentClasses = match ($align) {
        'center' => 'text-center',
        'end' => 'text-end',
        default => 'text-start',
    };

    $ariaSort = $sorted ? ($direction === 'desc' ? 'descending' : 'ascending') : 'none';
@endphp

<th
    scope="col"
    {{ $attributes->only('class')->merge(['class' => "px-4 py-3 font-medium whitespace-nowrap text-neutral-500 dark:text-neutral-400 {$alignmentClasses}"]) }}
    @if ($sortable) aria-sort="{{ $ariaSort }}" @endif
>
    @if ($sortable)
        <button
            {{ $attributes->except('class')->merge(['type' => 'button']) }}
            @class([
                'group/sort inline-flex cursor-pointer items-center gap-1 rounded-md font-medium transition-colors hover:text-neutral-900 focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent dark:hover:text-neutral-100',
                'text-neutral-900 dark:text-neutral-100' => $sorted,
            ])
        >
            {{ $slot }}

            <x-icon.chevron-down
                stroke-width="2"
                @class([
                    'size-3.5 shrink-0 transition',
                    'rotate-180' => $sorted && $direction !== 'desc',
                    'opacity-0 group-hover/sort:opacity-50' => ! $sorted,
                ])
            />
        </button>
    @else
        {{ $slot }}
    @endif
</th>
