{{--
    A collapsible sidebar entry. It starts open when one of its items is the current page.

    Usage:
    <x-sidebar.submenu icon="users" :heading="__('Users')" :current="request()->routeIs('users.*', 'roles.*')">
        <x-sidebar.item :href="route('users.index')" :current="request()->routeIs('users.*')">Users</x-sidebar.item>
        <x-sidebar.item :href="route('roles.index')" :current="request()->routeIs('roles.*')">Roles</x-sidebar.item>
    </x-sidebar.submenu>
--}}
@props([
    'heading',
    'icon' => null,
    'current' => false,
])

<div {{ $attributes }} x-data="{ isOpen: @js((bool) $current) }" x-id="['sidebar-submenu']">
    <button
        type="button"
        x-on:click="isOpen = ! isOpen"
        x-bind:aria-expanded="isOpen.toString()"
        x-bind:aria-controls="$id('sidebar-submenu')"
        aria-expanded="{{ $current ? 'true' : 'false' }}"
        @class([
            'flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2 text-start text-sm font-medium transition-colors hover:bg-neutral-200/60 focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent dark:hover:bg-white/5',
            'text-neutral-900 dark:text-neutral-100' => $current,
            'text-neutral-600 hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100' => ! $current,
        ])
    >
        @if ($icon)
            <x-icon :name="$icon" class="size-5 shrink-0" />
        @endif

        <span class="flex-1 truncate">{{ $heading }}</span>

        <x-icon.chevron-down
            class="size-4 shrink-0 text-neutral-400 transition-transform duration-200 dark:text-neutral-500"
            x-bind:class="isOpen && 'rotate-180'"
            @class(['rotate-180' => $current])
        />
    </button>

    <div
        x-bind:id="$id('sidebar-submenu')"
        x-show="isOpen"
        x-collapse
        @unless ($current) style="display: none" @endunless
    >
        <div class="ms-5 mt-1 space-y-1 border-s border-neutral-200 ps-3 dark:border-neutral-800">
            {{ $slot }}
        </div>
    </div>
</div>
