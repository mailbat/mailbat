{{--
    The subscriber's own preferences page. State: form (their lists, name and data), deletion (the second step of
    deleting), deleted or invalid (bad link).
--}}
<x-layouts::auth width="max-w-md">
    @switch ($state)
        @case ('form')
            <div class="text-center">
                <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.preferences.form.heading') }}</h1>
                <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriptions.preferences.form.body', ['email' => $subscriber->email]) }}</p>
            </div>

            <x-auth-session-status class="text-center" :status="session('preferences_saved') ? __('subscriptions.preferences.form.saved') : null" data-test="preferences-saved" />

            <form method="POST" action="{{ request()->fullUrl() }}" class="flex flex-col gap-6">
                @csrf

                <section class="flex flex-col gap-3">
                    <h2 class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.preferences.form.lists_heading') }}</h2>

                    @if ($subscriber->status === \App\Enums\SubscriberStatus::Bounced)
                        <p class="text-sm text-amber-600 dark:text-amber-400" data-test="preferences-bounced">{{ __('subscriptions.preferences.form.bounced') }}</p>
                    @elseif ($memberships->isEmpty())
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriptions.preferences.form.no_lists') }}</p>
                    @else
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">
                            {{ $subscriber->status === \App\Enums\SubscriberStatus::Unsubscribed ? __('subscriptions.preferences.form.unsubscribed') : __('subscriptions.preferences.form.lists_body') }}
                        </p>

                        <div class="flex flex-col gap-3">
                            @foreach ($memberships as $membership)
                                <div>
                                    <x-checkbox
                                        id="list-{{ $membership->mailingList->uuid }}"
                                        name="lists[]"
                                        value="{{ $membership->mailingList->uuid }}"
                                        :checked="$subscriber->status !== \App\Enums\SubscriberStatus::Unsubscribed && is_null($membership->unsubscribed_at)"
                                        :label="$membership->mailingList->name"
                                    />
                                    @if ($membership->mailingList->description)
                                        <p class="ms-8 mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ $membership->mailingList->description }}</p>
                                    @endif
                                    @if ($subscriber->status !== \App\Enums\SubscriberStatus::Unsubscribed && $membership->awaitsConfirmation())
                                        <p class="ms-8 mt-1 text-xs text-amber-600 dark:text-amber-400">{{ __('subscriptions.preferences.form.awaiting_confirmation') }}</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>

                <section class="flex flex-col gap-4">
                    <h2 class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.preferences.form.name_heading') }}</h2>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <x-input name="last_name" :label="__('subscription_forms.public.last_name')" :value="old('last_name', $subscriber->last_name)" autocomplete="family-name" />
                            @error('last_name')
                                <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="space-y-2">
                            <x-input name="first_name" :label="__('subscription_forms.public.first_name')" :value="old('first_name', $subscriber->first_name)" autocomplete="given-name" />
                            @error('first_name')
                                <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </section>

                <x-button type="submit" variant="primary" class="w-full" data-test="save-preferences-button">{{ __('subscriptions.preferences.form.save') }}</x-button>
            </form>

            <section class="flex flex-col gap-3 border-t border-neutral-200 pt-6 dark:border-neutral-800">
                <h2 class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.preferences.form.data_heading') }}</h2>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriptions.preferences.form.data_body') }}</p>

                <div class="grid gap-3 sm:grid-cols-2">
                    <x-button :href="\Illuminate\Support\Facades\URL::signedRoute('subscriptions.preferences.export', ['subscriber' => $subscriber])" icon="arrow-down-tray" data-test="export-data-link">
                        {{ __('subscriptions.preferences.form.export') }}
                    </x-button>
                    <x-button :href="\Illuminate\Support\Facades\URL::signedRoute('subscriptions.preferences.delete', ['subscriber' => $subscriber])" variant="ghost" class="text-red-600 dark:text-red-400" data-test="delete-data-link">
                        {{ __('subscriptions.preferences.form.delete') }}
                    </x-button>
                </div>
            </section>
            @break

        @case ('deletion')
            <div class="flex flex-col gap-6 text-center">
                <div>
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.preferences.deletion.heading') }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriptions.preferences.deletion.body', ['email' => $subscriber->email]) }}</p>
                </div>

                <form method="POST" action="{{ request()->fullUrl() }}" class="flex flex-col gap-3">
                    @csrf

                    <x-button type="submit" variant="danger" class="w-full" data-test="delete-data-button">{{ __('subscriptions.preferences.deletion.button') }}</x-button>
                    <x-button :href="$subscriber->preferencesUrl()" variant="ghost" class="w-full">{{ __('subscriptions.preferences.deletion.cancel') }}</x-button>
                </form>
            </div>
            @break

        @case ('deleted')
            <div class="flex flex-col gap-6 text-center">
                <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-green-100 text-green-600 dark:bg-green-500/15 dark:text-green-400">
                    <x-icon.check class="size-6" stroke-width="2" />
                </div>
                <div>
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.preferences.deleted.heading') }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriptions.preferences.deleted.body', ['email' => $subscriber->email]) }}</p>
                </div>
            </div>
            @break

        @default
            <div class="flex flex-col gap-6 text-center">
                <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400">
                    <x-icon.exclamation-triangle class="size-6" />
                </div>
                <div>
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriptions.preferences.invalid.heading') }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriptions.preferences.invalid.body') }}</p>
                </div>
            </div>
    @endswitch
</x-layouts::auth>
