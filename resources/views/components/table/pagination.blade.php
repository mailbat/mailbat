{{--
    Livewire pagination for a length-aware paginator (the component must use the WithPagination trait).
--}}
@props([
    'paginator',
])

@php
    $pageName = $paginator->getPageName();
    $currentPage = $paginator->currentPage();
    $lastPage = $paginator->lastPage();

    // The first and last page, and the pages around the current one; gaps become null (rendered as an ellipsis).
    $pages = collect(range(1, $lastPage))
        ->filter(fn (int $page): bool => $page === 1 || $page === $lastPage || abs($page - $currentPage) <= 1)
        ->values()
        ->reduce(function (array $carry, int $page): array {
            $previousPage = end($carry);

            if ($previousPage !== false && $page - $previousPage > 1) {
                $carry[] = null;
            }

            $carry[] = $page;

            return $carry;
        }, []);

    $buttonClasses = 'inline-flex min-w-9 cursor-pointer items-center justify-center rounded-lg px-2.5 py-2 text-sm font-medium transition-colors focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent disabled:pointer-events-none disabled:opacity-40';
    $idleClasses = 'text-neutral-700 hover:bg-neutral-100 dark:text-neutral-300 dark:hover:bg-white/5';
@endphp

<nav {{ $attributes->merge(['class' => 'flex flex-col items-center justify-between gap-3 sm:flex-row']) }} aria-label="{{ __('Pagination Navigation') }}">
    <p class="text-sm text-neutral-500 dark:text-neutral-400">
        {{ __('Showing :first to :last of :total results', [
            'first' => $paginator->firstItem(),
            'last' => $paginator->lastItem(),
            'total' => $paginator->total(),
        ]) }}
    </p>

    @if ($paginator->hasPages())
        <div class="flex items-center gap-1">
            <button
                type="button"
                class="{{ $buttonClasses }} {{ $idleClasses }}"
                wire:click="previousPage('{{ $pageName }}')"
                wire:loading.attr="disabled"
                @disabled($paginator->onFirstPage())
                aria-label="{{ __('Previous page') }}"
            >
                <x-icon.chevron-right class="size-4 rotate-180" />
            </button>

            @foreach ($pages as $page)
                @if (is_null($page))
                    <span class="px-1.5 text-sm text-neutral-400 dark:text-neutral-500">&hellip;</span>
                @elseif ($page === $currentPage)
                    <span class="{{ $buttonClasses }} bg-accent text-accent-foreground" aria-current="page">{{ $page }}</span>
                @else
                    <button
                        type="button"
                        class="{{ $buttonClasses }} {{ $idleClasses }}"
                        wire:key="{{ $pageName }}-{{ $page }}"
                        wire:click="gotoPage({{ $page }}, '{{ $pageName }}')"
                        aria-label="{{ __('Go to page :page', ['page' => $page]) }}"
                    >
                        {{ $page }}
                    </button>
                @endif
            @endforeach

            <button
                type="button"
                class="{{ $buttonClasses }} {{ $idleClasses }}"
                wire:click="nextPage('{{ $pageName }}')"
                wire:loading.attr="disabled"
                @disabled(! $paginator->hasMorePages())
                aria-label="{{ __('Next page') }}"
            >
                <x-icon.chevron-right class="size-4" />
            </button>
        </div>
    @endif
</nav>
