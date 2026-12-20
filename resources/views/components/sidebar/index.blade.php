{{--
    Off-canvas on mobile, docked on desktop. Expects to be placed inside the app layout's
    "group/app" element, whose data-mobile-open / data-desktop-closed attributes drive its visibility.
--}}
<aside
    {{ $attributes->merge([
        'id' => 'app-sidebar',
        'class' => 'invisible fixed inset-y-0 start-0 z-40 flex w-64 -translate-x-full flex-col bg-neutral-50 transition-[translate,visibility] duration-200 ease-out group-data-[mobile-open]/app:visible group-data-[mobile-open]/app:translate-x-0 lg:visible lg:translate-x-0 lg:group-data-[desktop-closed]/app:invisible lg:group-data-[desktop-closed]/app:-translate-x-full dark:bg-neutral-950',
    ]) }}
>
    {{ $slot }}
</aside>
