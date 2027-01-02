<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    @include('partials.head')
</head>
<body class="min-h-screen bg-white dark:bg-neutral-950">
    {{--
        Sidebar state: closed by default on mobile (off-canvas), open by default on desktop, where the last choice is remembered.
        The data attributes drive the Tailwind classes, so the server-rendered markup is already correct before Alpine boots.
    --}}
    @php
        // Written by the toggle below (unencrypted, see bootstrap/app.php) so the server renders the remembered desktop state.
        $isDesktopSidebarOpen = request()->cookie('sidebar_desktop_open') !== 'false';
    @endphp

    <div
        class="group/app min-h-screen"
        @unless ($isDesktopSidebarOpen) data-desktop-closed @endunless
        x-data="{
            isMobileSidebarOpen: false,
            isDesktopSidebarOpen: @js($isDesktopSidebarOpen),
            isDesktop() {
                return window.matchMedia('(min-width: 1024px)').matches;
            },
            isSidebarOpen() {
                return this.isDesktop() ? this.isDesktopSidebarOpen : this.isMobileSidebarOpen;
            },
            toggleSidebar() {
                if (this.isDesktop()) {
                    this.isDesktopSidebarOpen = ! this.isDesktopSidebarOpen;
                } else {
                    this.isMobileSidebarOpen = ! this.isMobileSidebarOpen;
                }
            },
        }"
        x-init="$watch('isDesktopSidebarOpen', (isOpen) => document.cookie = `sidebar_desktop_open=${isOpen}; path=/; max-age=31536000; SameSite=Lax`)"
        x-bind:data-mobile-open="isMobileSidebarOpen"
        x-bind:data-desktop-closed="! isDesktopSidebarOpen"
        x-on:keydown.escape.window="isMobileSidebarOpen = false"
    >
        <x-sidebar>
            <div class="flex h-16 shrink-0 items-center justify-between px-4">
                <a href="{{ route('dashboard') }}" wire:navigate>
                    <x-app-logo class="[&_img]:w-36" />
                </a>

                <button
                    type="button"
                    class="cursor-pointer rounded-lg p-2 text-neutral-500 hover:bg-neutral-200/60 hover:text-neutral-900 lg:hidden dark:text-neutral-400 dark:hover:bg-white/5 dark:hover:text-neutral-100"
                    x-on:click="isMobileSidebarOpen = false"
                    aria-label="{{ __('Close sidebar') }}"
                >
                    <x-icon.x-mark />
                </button>
            </div>

            <nav class="flex-1 space-y-6 overflow-y-auto px-3 py-4">
                <x-sidebar.group :heading="__('Platform')">
                    <x-sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        {{ __('Dashboard') }}
                    </x-sidebar.item>

                    @canany([\App\Enums\Permission::SubscribersView->value, \App\Enums\Permission::FieldsView->value])
                        <x-sidebar.submenu icon="user-group" :heading="__('Subscribers')" :current="request()->routeIs('subscribers.*', 'fields.*', 'blocklist.*')">
                            @can(\App\Enums\Permission::SubscribersView->value)
                                <x-sidebar.item :href="route('subscribers.index')" :current="request()->routeIs('subscribers.*')" wire:navigate>
                                    {{ __('Subscribers') }}
                                </x-sidebar.item>
                            @endcan
                            @can(\App\Enums\Permission::FieldsView->value)
                                <x-sidebar.item :href="route('fields.index')" :current="request()->routeIs('fields.*')" wire:navigate>
                                    {{ __('Custom fields') }}
                                </x-sidebar.item>
                            @endcan
                            @can(\App\Enums\Permission::SubscribersView->value)
                                <x-sidebar.item :href="route('blocklist.index')" :current="request()->routeIs('blocklist.*')" wire:navigate>
                                    {{ __('blocklist.meta.title') }}
                                </x-sidebar.item>
                            @endcan
                        </x-sidebar.submenu>
                    @endcanany

                    @canany([\App\Enums\Permission::ListsView->value, \App\Enums\Permission::SegmentsView->value, \App\Enums\Permission::FormsView->value])
                        <x-sidebar.submenu icon="queue-list" :heading="__('Lists')" :current="request()->routeIs('lists.*', 'segments.*', 'forms.*')">
                            @can(\App\Enums\Permission::ListsView->value)
                                <x-sidebar.item :href="route('lists.index')" :current="request()->routeIs('lists.*')" wire:navigate>
                                    {{ __('Lists') }}
                                </x-sidebar.item>
                            @endcan
                            @can(\App\Enums\Permission::SegmentsView->value)
                                <x-sidebar.item :href="route('segments.index')" :current="request()->routeIs('segments.*')" wire:navigate>
                                    {{ __('Segments') }}
                                </x-sidebar.item>
                            @endcan
                            @can(\App\Enums\Permission::FormsView->value)
                                <x-sidebar.item :href="route('forms.index')" :current="request()->routeIs('forms.*')" wire:navigate>
                                    {{ __('Subscription forms') }}
                                </x-sidebar.item>
                            @endcan
                        </x-sidebar.submenu>
                    @endcanany

                    @can(\App\Enums\Permission::CampaignsView->value)
                        <x-sidebar.item icon="paper-airplane" :href="route('campaigns.index')" :current="request()->routeIs('campaigns.*')" wire:navigate>
                            {{ __('Campaigns') }}
                        </x-sidebar.item>
                    @endcan

                    @can(\App\Enums\Permission::CampaignsView->value)
                        <x-sidebar.submenu icon="document-text" :heading="__('Content')" :current="request()->routeIs('email-templates.*', 'reusable-blocks.*', 'email-layouts.*', 'images.*')">
                            <x-sidebar.item :href="route('email-templates.index')" :current="request()->routeIs('email-templates.*')" wire:navigate>
                                {{ __('Template library') }}
                            </x-sidebar.item>
                            <x-sidebar.item :href="route('reusable-blocks.index')" :current="request()->routeIs('reusable-blocks.*')" wire:navigate>
                                {{ __('Reusable blocks') }}
                            </x-sidebar.item>
                            <x-sidebar.item :href="route('email-layouts.index')" :current="request()->routeIs('email-layouts.*')" wire:navigate>
                                {{ __('Email layouts') }}
                            </x-sidebar.item>
                            <x-sidebar.item :href="route('images.index')" :current="request()->routeIs('images.*')" wire:navigate>
                                {{ __('Image library') }}
                            </x-sidebar.item>
                        </x-sidebar.submenu>
                    @endcan
                </x-sidebar.group>

                <x-sidebar.group :heading="__('Settings')">
                    @canany([\App\Enums\Permission::UsersView->value, \App\Enums\Permission::RolesView->value])
                        <x-sidebar.submenu icon="users" :heading="__('Users')" :current="request()->routeIs('users.*', 'roles.*')">
                            @can(\App\Enums\Permission::UsersView->value)
                                <x-sidebar.item :href="route('users.index')" :current="request()->routeIs('users.*')" wire:navigate>
                                    {{ __('Users') }}
                                </x-sidebar.item>
                            @endcan
                            @can(\App\Enums\Permission::RolesView->value)
                                <x-sidebar.item :href="route('roles.index')" :current="request()->routeIs('roles.*')" wire:navigate>
                                    {{ __('Roles') }}
                                </x-sidebar.item>
                            @endcan
                        </x-sidebar.submenu>
                    @endcanany

                    @canany([\App\Enums\Permission::ApiTokensView->value, \App\Enums\Permission::WebhooksView->value, \App\Enums\Permission::AiAppsView->value])
                        <x-sidebar.submenu icon="key" :heading="__('Integrations')" :current="request()->routeIs('api-tokens.*', 'webhooks.*', 'ai-apps.index')">
                            @can(\App\Enums\Permission::ApiTokensView->value)
                                <x-sidebar.item :href="route('api-tokens.index')" :current="request()->routeIs('api-tokens.*')" wire:navigate>
                                    {{ __('API tokens') }}
                                </x-sidebar.item>
                            @endcan
                            @can(\App\Enums\Permission::WebhooksView->value)
                                <x-sidebar.item :href="route('webhooks.index')" :current="request()->routeIs('webhooks.*')" wire:navigate>
                                    {{ __('Webhooks') }}
                                </x-sidebar.item>
                            @endcan
                            @can(\App\Enums\Permission::AiAppsView->value)
                                <x-sidebar.item :href="route('ai-apps.index')" :current="request()->routeIs('ai-apps.index')" wire:navigate>
                                    {{ __('AI apps') }}
                                </x-sidebar.item>
                            @endcan
                        </x-sidebar.submenu>
                    @endcanany

                    @can(\App\Enums\Permission::SettingsView->value)
                        <x-sidebar.item icon="cog-6-tooth" :href="route('system-settings.edit')" :current="request()->routeIs('system-settings.*')" wire:navigate>
                            {{ __('System settings') }}
                        </x-sidebar.item>

                        <x-sidebar.item icon="server-stack" :href="route('senders.index')" :current="request()->routeIs('senders.*')" wire:navigate>
                            {{ __('senders.meta.title') }}
                        </x-sidebar.item>
                    @endcan

                    @can(\App\Enums\Permission::SettingsView->value)
                        <x-sidebar.item icon="exclamation-triangle" :href="route('failed-jobs.index')" :current="request()->routeIs('failed-jobs.*')" wire:navigate>
                            {{ __('Failed jobs') }}
                        </x-sidebar.item>
                    @endcan

                    <x-sidebar.item icon="user" :href="route('profile.edit')" :current="request()->routeIs('profile.edit', 'security.edit', 'appearance.edit')" wire:navigate>
                        {{ __('Profile settings') }}
                    </x-sidebar.item>
                </x-sidebar.group>
            </nav>

            <div class="shrink-0 px-4 py-3 text-xs text-neutral-500 dark:text-neutral-400">
                <a
                    href="https://github.com/mailbat/mailbat/releases/tag/v{{ config('app.version') }}"
                    target="_blank"
                    rel="noopener"
                    class="hover:text-neutral-900 dark:hover:text-neutral-100"
                    data-test="app-version"
                >
                    Mailbat v{{ config('app.version') }}
                </a>
            </div>
        </x-sidebar>

        {{-- Mobile backdrop --}}
        <div
            class="fixed inset-0 z-30 hidden bg-black/50 group-data-[mobile-open]/app:block lg:group-data-[mobile-open]/app:hidden"
            x-on:click="isMobileSidebarOpen = false"
            aria-hidden="true"
        ></div>

        <div class="flex mx-2 min-h-screen flex-col transition-[padding] duration-200 ease-out lg:ps-64 lg:group-data-[desktop-closed]/app:ps-0">
            <header class="sticky rounded-t-lg mt-2 top-0 z-20 flex h-16 shrink-0 items-center gap-3 border border-neutral-200 bg-white/80 px-4 backdrop-blur lg:px-6 dark:border-neutral-800 dark:bg-neutral-900">
                <button
                    type="button"
                    class="cursor-pointer rounded-lg p-2 text-neutral-500 hover:bg-neutral-100 hover:text-neutral-900 dark:text-neutral-400 dark:hover:bg-white/5 dark:hover:text-neutral-100"
                    x-on:click="toggleSidebar()"
                    x-bind:aria-expanded="isSidebarOpen().toString()"
                    aria-controls="app-sidebar"
                    aria-label="{{ __('Toggle sidebar') }}"
                >
                    <x-icon.bars-3 />
                </button>

                <a href="{{ route('dashboard') }}" class="lg:hidden" wire:navigate>
                    <x-app-logo class="[&_img]:w-28" />
                </a>

                <a
                    href="https://mailbat.dev/sponsors"
                    target="_blank"
                    rel="noopener"
                    class="ms-auto rounded-lg p-2 text-rose-500 hover:bg-rose-50 hover:text-rose-600 dark:text-rose-400 dark:hover:bg-rose-500/10 dark:hover:text-rose-300"
                    title="{{ __('Support Mailbat') }}"
                    aria-label="{{ __('Support Mailbat') }}"
                    data-test="sponsor-link"
                >
                    <x-icon.heart />
                </a>

                <x-dropdown align="end" width="w-64">
                    <x-slot:trigger :aria-label="__('User menu')" class="p-1 sm:pe-2 hover:bg-neutral-100 dark:hover:bg-white/5" data-test="user-menu-button">
                        <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent text-xs font-semibold text-accent-foreground">
                            {{ auth()->user()->initials() }}
                        </span>
                        <span class="hidden max-w-40 truncate text-sm font-medium text-neutral-900 sm:inline dark:text-neutral-100">{{ auth()->user()->name }}</span>
                        <x-icon.chevron-down class="hidden size-4 text-neutral-500 sm:block dark:text-neutral-400" />
                    </x-slot:trigger>

                    <div class="flex items-center gap-3 px-3 py-2">
                        <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-accent text-sm font-semibold text-accent-foreground">
                            {{ auth()->user()->initials() }}
                        </span>
                        <div class="min-w-0 text-sm leading-tight">
                            <div class="truncate font-medium text-neutral-900 dark:text-neutral-100">{{ auth()->user()->name }}</div>
                            <div class="truncate text-neutral-500 dark:text-neutral-400">{{ auth()->user()->email }}</div>
                        </div>
                    </div>

                    <x-dropdown.separator />

                    <x-dropdown.item icon="user" :href="route('profile.edit')" wire:navigate>
                        {{ __('Profile settings') }}
                    </x-dropdown.item>

                    <x-dropdown.separator />

                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <x-dropdown.item icon="arrow-right-start-on-rectangle" type="submit" variant="danger">
                            {{ __('Log out') }}
                        </x-dropdown.item>
                    </form>
                </x-dropdown>
            </header>

            <main class="flex flex-1 border-x border-neutral-200 dark:border-neutral-800 flex-col gap-6 p-4 lg:p-6 dark:bg-neutral-900">
                <x-background-processes-notice />
                <x-failed-jobs-notice />

                {{ $slot }}
            </main>
        </div>
    </div>

    @persist('toast')
        <x-toast />
    @endpersist

    @fluxScripts
</body>
</html>
