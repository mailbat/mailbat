<x-layouts::auth>
    <div class="flex flex-col gap-6 text-center">
        @switch ($state)
            @case ('pending')
                <div>
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.unsubscribe.pending.heading') }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">
                        {{ __('subscriptions.unsubscribe.pending.body', ['email' => $subscriber->email]) }}
                    </p>
                </div>

                <form method="POST" action="{{ request()->fullUrl() }}">
                    @csrf

                    <x-button type="submit" variant="danger" class="w-full" data-test="unsubscribe-button">
                        {{ __('subscriptions.unsubscribe.pending.button') }}
                    </x-button>
                </form>

                <a href="{{ $subscriber->preferencesUrl() }}" class="text-sm text-neutral-500 underline hover:text-neutral-700 dark:text-neutral-400 dark:hover:text-neutral-200" data-test="preferences-link">
                    {{ __('subscriptions.unsubscribe.pending.preferences') }}
                </a>
                @break

            @case ('unsubscribed')
            @case ('already_unsubscribed')
                <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-green-100 text-green-600 dark:bg-green-500/15 dark:text-green-400">
                    <x-icon.check class="size-6" stroke-width="2" />
                </div>
                <div>
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __("subscriptions.unsubscribe.{$state}.heading") }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">
                        {{ __("subscriptions.unsubscribe.{$state}.body", ['email' => $subscriber->email]) }}
                    </p>
                </div>

                @if ($reasonUrl)
                    {{-- Optional: the subscriber is unsubscribed already, answering only tells why. --}}
                    <form method="POST" action="{{ $reasonUrl }}" class="flex flex-col gap-4 rounded-lg border border-neutral-200 p-4 text-start dark:border-neutral-800" data-test="unsubscribe-reason-form">
                        @csrf

                        <fieldset class="flex flex-col gap-3">
                            <legend class="mb-3 text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.unsubscribe.reason.question') }}</legend>

                            @foreach (\App\Enums\UnsubscribeReason::cases() as $reason)
                                <label class="flex cursor-pointer items-center gap-3 text-sm text-neutral-900 dark:text-neutral-100">
                                    <input type="radio" name="reason" value="{{ $reason->value }}" required class="size-4 shrink-0 accent-accent" />
                                    {{ $reason->label() }}
                                </label>
                            @endforeach
                        </fieldset>

                        <x-button type="submit" class="w-full" data-test="unsubscribe-reason-button">{{ __('subscriptions.unsubscribe.reason.button') }}</x-button>
                    </form>
                @endif
                @break

            @case ('reason_given')
                <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-green-100 text-green-600 dark:bg-green-500/15 dark:text-green-400">
                    <x-icon.check class="size-6" stroke-width="2" />
                </div>
                <div>
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.unsubscribe.reason.thanks_heading') }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriptions.unsubscribe.reason.thanks_body') }}</p>
                </div>
                @break

            @default
                <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400">
                    <x-icon.exclamation-triangle class="size-6" />
                </div>
                <div>
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.unsubscribe.invalid.heading') }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriptions.unsubscribe.invalid.body') }}</p>
                </div>
        @endswitch

        <x-privacy-policy-link />
    </div>
</x-layouts::auth>
