{{--
    A button that opens the CSV download formats of an export: <x-export-menu :href="route('subscribers.export', $filters)" />

    "href" is the export address, with its filters; each format adds its "format" parameter. The links are plain, not
    wire:navigate, so the browser downloads the file.
--}}
@props([
    'href',
])

@php
    $separator = str_contains($href, '?') ? '&' : '?';
@endphp

<x-dropdown align="end" width="w-72" {{ $attributes }}>
    <x-slot:trigger class="w-full justify-center border border-neutral-200 px-4 py-3 text-sm font-medium text-neutral-900 shadow-xs hover:bg-neutral-50 sm:w-auto dark:border-neutral-700 dark:text-neutral-100 dark:hover:bg-neutral-800" data-test="export-menu-button">
        <x-icon.arrow-down-tray class="size-5 shrink-0" />
        {{ __('subscribers.export.button') }}
        <x-icon.chevron-down class="size-4 text-neutral-500 dark:text-neutral-400" />
    </x-slot:trigger>

    <x-dropdown.item icon="document-text" :href="$href.$separator.'format=excel'">
        {{ __('subscribers.export.formats.excel') }}
    </x-dropdown.item>
    <x-dropdown.item icon="document-text" :href="$href.$separator.'format=standard'">
        {{ __('subscribers.export.formats.standard') }}
    </x-dropdown.item>
</x-dropdown>
