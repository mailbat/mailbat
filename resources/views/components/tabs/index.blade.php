{{--
    Usage:
    <x-tabs :label="__('Settings groups')">
        <x-tabs.tab :current="$group === 'site'" wire:click="selectGroup('site')">Site</x-tabs.tab>
        <x-tabs.tab :current="$group === 'mail'" :href="route('...')">Mail</x-tabs.tab>
    </x-tabs>

    Too many tabs for the width scroll sideways, without a visible scrollbar.
--}}
@props([
    'label' => null,
])

<div
    role="tablist"
    @if (! is_null($label)) aria-label="{{ $label }}" @endif
    {{ $attributes->merge(['class' => 'flex gap-1 overflow-x-auto [scrollbar-width:none] shadow-[inset_0_-1px_0_0] shadow-neutral-200 dark:shadow-neutral-800 [&::-webkit-scrollbar]:hidden']) }}
>
    {{ $slot }}
</div>
