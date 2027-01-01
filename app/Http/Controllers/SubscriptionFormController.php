<?php

namespace App\Http\Controllers;

use App\Actions\ProofOfWorkCaptcha;
use App\Enums\CustomFieldType;
use App\Models\SubscriptionForm;
use App\Rules\NotBlocked;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The public side of the subscription forms. Every form posts to store(), the hosted ones from their own page (show()),
 * the embedded ones from other websites.
 *
 * While a privacy policy address is set (see SubscriptionForm::privacyPolicyUrl()), the visitor has to accept it.
 *
 * Bots are kept off by a honeypot field, which people do not see and so leave empty, and by the "subscription-forms"
 * rate limit. A filled honeypot gets the usual success answer, so a bot cannot tell it was caught. A form can also ask
 * for a solved proof-of-work captcha (see ProofOfWorkCaptcha), whose challenge the browser fetches from challenge().
 */
class SubscriptionFormController extends Controller
{
    /**
     * The name of the honeypot field. It looks like a field worth filling for a bot, and is hidden from people.
     */
    public const string HONEYPOT_FIELD = 'website';

    public function show(SubscriptionForm $subscriptionForm): View
    {
        $subscriptionForm->loadMissing('mailingList');

        return view('subscription-forms.show', [
            'form' => $subscriptionForm,
            'state' => match (true) {
                session('subscribed') === $subscriptionForm->uuid => 'subscribed',
                ! $subscriptionForm->acceptsSubscriptions() => 'unavailable',
                default => 'form',
            },
        ]);
    }

    /**
     * A new captcha challenge for the form. Embedded forms fetch it from other websites, so anyone may read it.
     */
    public function challenge(SubscriptionForm $subscriptionForm, ProofOfWorkCaptcha $captcha): JsonResponse
    {
        abort_unless($subscriptionForm->requires_captcha, 404);

        return response()->json($captcha->challenge(), headers: [
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function store(Request $request, SubscriptionForm $subscriptionForm, ProofOfWorkCaptcha $captcha): RedirectResponse|View
    {
        $subscriptionForm->loadMissing('mailingList');

        if (! $subscriptionForm->acceptsSubscriptions()) {
            return view('subscription-forms.show', ['form' => $subscriptionForm, 'state' => 'unavailable']);
        }

        if (filled($request->input(self::HONEYPOT_FIELD))) {
            return $this->succeeded($subscriptionForm);
        }

        $input = [
            'email' => Str::lower(trim((string) $request->input('email'))),
            'first_name' => trim((string) $request->input('first_name')) ?: null,
            'last_name' => trim((string) $request->input('last_name')) ?: null,
        ];

        if (! $subscriptionForm->collects_names) {
            $input['first_name'] = $input['last_name'] = null;
        }

        $fieldRules = [];
        $fieldNames = [];
        $subscriptionForm->loadMissing('customFields');

        foreach ($subscriptionForm->customFields as $field) {
            $input['fields'][$field->key] = trim((string) data_get($request->input('fields'), $field->key)) ?: null;
            $fieldRules["fields.{$field->key}"] = ['nullable', ...$field->type->valueRules()];
            $fieldNames["fields.{$field->key}"] = $field->label;
        }

        $requiresPrivacyConsent = ! is_null(SubscriptionForm::privacyPolicyUrl());
        $input['privacy'] = $request->boolean('privacy');

        $validator = Validator::make($input, [
            'email' => ['required', 'email', 'max:255', new NotBlocked],
            'privacy' => $requiresPrivacyConsent ? ['accepted'] : [],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            ...$fieldRules,
        ], attributes: [
            ...$fieldNames,
            'email' => __('subscription_forms.public.email'),
            'first_name' => __('subscription_forms.public.first_name'),
            'last_name' => __('subscription_forms.public.last_name'),
            'privacy' => __('subscriptions.privacy_policy'),
        ]);

        // Checked only when the rest of the input is valid, as the check uses the solution up.
        $validator->after(function ($validator) use ($request, $subscriptionForm, $captcha): void {
            if ($subscriptionForm->requires_captcha && $validator->errors()->isEmpty() && ! $captcha->verify($request->input(ProofOfWorkCaptcha::FIELD))) {
                $validator->errors()->add('captcha', __('subscription_forms.public.captcha_failed'));
            }
        });

        // Always back to the form's own page: the page an embedded form was posted from cannot show the errors.
        if ($validator->fails()) {
            return redirect()->route('subscription-forms.show', $subscriptionForm)
                ->withErrors($validator)
                ->withInput($request->only('email', 'first_name', 'last_name', 'fields'));
        }

        // The validator checked these very values.
        $subscriptionForm->subscribe([
            'email' => $input['email'],
            'first_name' => $input['first_name'],
            'last_name' => $input['last_name'],
            'attributes' => $this->attributesOf($subscriptionForm, $input['fields'] ?? []),
        ], $request->ip());

        return $this->succeeded($subscriptionForm);
    }

    /**
     * The filled-in custom fields as subscriber attributes; a number is stored as a number.
     *
     * @param  array<string, string|null>  $values
     * @return array<string, int|float|string>
     */
    private function attributesOf(SubscriptionForm $subscriptionForm, array $values): array
    {
        $attributes = [];

        foreach ($subscriptionForm->customFields as $field) {
            $value = $values[$field->key] ?? null;

            if (filled($value)) {
                $attributes[$field->key] = $field->type === CustomFieldType::Number ? $this->numberOf($value) : $value;
            }
        }

        return $attributes;
    }

    /**
     * The validated (numeric) answer as a number: a whole number as an int, any other as a float.
     */
    private function numberOf(string $value): int|float
    {
        return is_numeric($value) ? $value + 0 : 0;
    }

    /**
     * Where the visitor goes after subscribing: the redirect address of an embedded form, or the form's own page,
     * which then shows the success text.
     */
    private function succeeded(SubscriptionForm $subscriptionForm): RedirectResponse
    {
        if ($subscriptionForm->redirectsAway()) {
            return redirect()->away($subscriptionForm->redirect_url);
        }

        return redirect()->route('subscription-forms.show', $subscriptionForm)->with('subscribed', $subscriptionForm->uuid);
    }
}
