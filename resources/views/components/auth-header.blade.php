@props([
    'title',
    'description',
])

<div class="flex w-full flex-col text-center">
    <h1 class="text-2xl font-medium text-neutral-900 dark:text-white">{{ $title }}</h1>
    <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ $description }}</p>
</div>
