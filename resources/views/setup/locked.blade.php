<x-layouts::auth>
    <div class="flex flex-col gap-6 text-center">
        <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-neutral-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300">
            <x-icon.lock-closed class="size-6" stroke-width="2" />
        </div>

        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('setup.locked.heading') }}</h1>
            <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ __('setup.locked.body') }}</p>
        </div>

        <div class="flex flex-col gap-3 text-start text-sm text-neutral-600 dark:text-neutral-400">
            <p>{{ __('setup.locked.server') }}</p>
            <code class="block rounded-md bg-neutral-100 px-3 py-2 font-mono text-xs text-neutral-900 dark:bg-neutral-800 dark:text-neutral-100">php artisan mailbat:setup-url</code>
            <p>{{ __('setup.locked.docker') }}</p>
            <code class="block rounded-md bg-neutral-100 px-3 py-2 font-mono text-xs text-neutral-900 dark:bg-neutral-800 dark:text-neutral-100">docker compose exec app php artisan mailbat:setup-url</code>
        </div>
    </div>
</x-layouts::auth>
