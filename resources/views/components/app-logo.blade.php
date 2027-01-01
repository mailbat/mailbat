@props([
    'sidebar' => false,
])

<div {{ $attributes }}>
    <img
        src="{{ asset('img/m-mailbat-logo-dark.png') }}"
        alt="{{ config('app.name', 'Mailbat') }}"
        class="block w-32 lg:w-48 dark:hidden"
    />
    <img
        src="{{ asset('img/m-mailbat-logo-light.png') }}"
        alt="{{ config('app.name', 'Mailbat') }}"
        class="hidden w-32 lg:w-48 dark:block"
    />
</div>
