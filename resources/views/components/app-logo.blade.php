@props([
    'sidebar' => false,
])

<div {{ $attributes }}>
    <img
        src="{{ asset('images/mailbat-dark-logo.png') }}"
        alt="{{ config('app.name', 'Mailbat') }}"
        class="block w-32 lg:w-48 dark:hidden"
    />
    <img
        src="{{ asset('images/mailbat-light-logo.png') }}"
        alt="{{ config('app.name', 'Mailbat') }}"
        class="hidden w-32 lg:w-48 dark:block"
    />
</div>
