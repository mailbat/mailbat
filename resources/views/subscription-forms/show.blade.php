{{--
    The public page of a subscription form: the form itself, the success text after subscribing, or a notice when the
    form takes no subscriptions. State: form, subscribed or unavailable.
--}}
<x-layouts::auth>
    <div class="flex flex-col gap-6">
        @switch ($state)
            @case ('subscribed')
                <div class="text-center">
                    <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-green-100 text-green-600 dark:bg-green-500/15 dark:text-green-400">
                        <x-icon.check class="size-6" stroke-width="2" />
                    </div>
                    <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscription_forms.public.success_heading') }}</h1>
                    <p class="mt-2 text-sm whitespace-pre-line text-neutral-500 dark:text-neutral-400" data-test="success-text">{{ $form->successText() }}</p>
                </div>
                @break

            @case ('unavailable')
                <div class="text-center">
                    <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400">
                        <x-icon.exclamation-triangle class="size-6" />
                    </div>
                    <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscription_forms.public.unavailable_heading') }}</h1>
                    <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscription_forms.public.unavailable_body') }}</p>
                </div>
                @break

            @default
                <div class="text-center">
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ $form->heading }}</h1>
                    @if ($form->description)
                        <p class="mt-2 text-sm whitespace-pre-line text-neutral-500 dark:text-neutral-400">{{ $form->description }}</p>
                    @endif
                </div>

                <form method="POST" action="{{ route('subscription-forms.store', $form) }}" class="flex flex-col gap-5" @if ($form->requires_captcha) data-mailbat-captcha="{{ route('subscription-forms.challenge', $form) }}" @endif>
                    @csrf

                    <div class="space-y-2">
                        <x-input type="email" name="email" :label="__('subscription_forms.public.email')" :value="old('email')" autocomplete="email" required autofocus />
                        @error('email')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    @if ($form->collects_names)
                        <div class="grid gap-5 sm:grid-cols-2">
                            <div class="space-y-2">
                                <x-input name="last_name" :label="__('subscription_forms.public.last_name')" :value="old('last_name')" autocomplete="family-name" />
                                @error('last_name')
                                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                @enderror
                            </div>
                            <div class="space-y-2">
                                <x-input name="first_name" :label="__('subscription_forms.public.first_name')" :value="old('first_name')" autocomplete="given-name" />
                                @error('first_name')
                                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    @endif

                    @foreach ($form->customFields as $field)
                        <div class="space-y-2">
                            <x-input
                                :type="$field->type->inputType()"
                                :step="$field->type === \App\Enums\CustomFieldType::Number ? 'any' : null"
                                name="fields[{{ $field->key }}]"
                                id="field-{{ $field->key }}"
                                :label="$field->label"
                                :value="old('fields.'.$field->key)"
                            />
                            @error('fields.'.$field->key)
                                <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                    @endforeach

                    {{-- Honeypot: hidden from people, so only bots fill it in. --}}
                    <div class="absolute -start-[9999px] size-px overflow-hidden" aria-hidden="true">
                        <label for="{{ \App\Http\Controllers\SubscriptionFormController::HONEYPOT_FIELD }}">{{ __('subscription_forms.public.honeypot') }}</label>
                        <input type="text" id="{{ \App\Http\Controllers\SubscriptionFormController::HONEYPOT_FIELD }}" name="{{ \App\Http\Controllers\SubscriptionFormController::HONEYPOT_FIELD }}" tabindex="-1" autocomplete="off" />
                    </div>

                    @if ($privacyPolicyUrl = \App\Models\SubscriptionForm::privacyPolicyUrl())
                        @php
                            $privacyLink = '<a href="'.e($privacyPolicyUrl).'" target="_blank" rel="noopener noreferrer" class="underline" data-test="privacy-policy-link">'.e(__('subscription_forms.public.privacy_policy_link')).'</a>';
                            $privacyLabel = new \Illuminate\Support\HtmlString(__('subscription_forms.public.privacy_consent', ['link' => $privacyLink]));
                        @endphp

                        <div class="space-y-2" data-test="privacy-consent">
                            <x-checkbox id="privacy" name="privacy" value="1" required :checked="(bool) old('privacy')" :label="$privacyLabel" />
                            @error('privacy')
                                <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    @if ($form->requires_captcha)
                        <input type="hidden" name="{{ \App\Actions\ProofOfWorkCaptcha::FIELD }}" value="" />
                        @error('captcha')
                            <p class="text-sm text-red-600 dark:text-red-400" data-test="captcha-error">{{ $message }}</p>
                        @enderror
                    @endif

                    <x-button type="submit" variant="primary" class="w-full" data-test="subscribe-button">{{ $form->button_label }}</x-button>
                </form>

                @if ($form->requires_captcha)
                    <script src="{{ asset('captcha.js').'?v='.config('app.version') }}" defer nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}"></script>
                @endif
        @endswitch
    </div>
</x-layouts::auth>
