<x-layouts::auth>
    <div class="flex flex-col gap-6 text-center">
        @switch ($state)
            @case ('pending')
                <div>
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.page.pending.heading') }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">
                        {{ __('subscriptions.page.pending.body', ['email' => $subscriber->email, 'list' => $mailingList->name]) }}
                    </p>
                </div>

                <form method="POST" action="{{ request()->fullUrl() }}">
                    @csrf

                    <x-button type="submit" variant="primary" class="w-full" data-test="confirm-subscription-button">
                        {{ __('subscriptions.page.pending.button') }}
                    </x-button>
                </form>
                @break

            @case ('confirmed')
            @case ('already_confirmed')
                <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-green-100 text-green-600 dark:bg-green-500/15 dark:text-green-400">
                    <x-icon.check class="size-6" stroke-width="2" />
                </div>
                <div>
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __("subscriptions.page.{$state}.heading") }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">
                        {{ __("subscriptions.page.{$state}.body", ['email' => $subscriber->email, 'list' => $mailingList->name]) }}
                    </p>
                </div>
                @break

            @default
                <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400">
                    <x-icon.exclamation-triangle class="size-6" />
                </div>
                <div>
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __("subscriptions.page.{$state}.heading") }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ __("subscriptions.page.{$state}.body") }}</p>
                </div>
        @endswitch

        <x-privacy-policy-link />
    </div>
</x-layouts::auth>
