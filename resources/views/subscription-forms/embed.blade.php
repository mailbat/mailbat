{{--
    The HTML of an embedded subscription form, shown to be copied on the form's edit page. It is styled inline only
    lightly, so it takes on the look of the website it is pasted into.

    The conditions are plain PHP on purpose: rendered inside a Livewire page, the @if directive would put Livewire's
    morph markers (HTML comments) into the code that is copied.
--}}
@php
    $honeypotField = \App\Http\Controllers\SubscriptionFormController::HONEYPOT_FIELD;
    $fieldStyle = 'display:block;width:100%;box-sizing:border-box;margin-top:4px;padding:8px 10px;border:1px solid #d4d4d4;border-radius:6px;font:inherit;';
    $privacyPolicyUrl = \App\Models\SubscriptionForm::privacyPolicyUrl();
@endphp
<form method="POST" action="{{ route('subscription-forms.store', $form) }}" accept-charset="UTF-8"<?php if ($form->requires_captcha): ?> data-mailbat-captcha="{{ route('subscription-forms.challenge', $form) }}"<?php endif; ?> style="display:flex;flex-direction:column;gap:12px;max-width:420px;">
  <strong style="font-size:1.125em;">{{ $form->heading }}</strong>
<?php if (filled($form->description)): ?>
  <p style="margin:0;">{{ $form->description }}</p>
<?php endif; ?>
  <label>{{ __('subscription_forms.public.email') }}
    <input type="email" name="email" required autocomplete="email" style="{{ $fieldStyle }}">
  </label>
<?php if ($form->collects_names): ?>
  <label>{{ __('subscription_forms.public.last_name') }}
    <input type="text" name="last_name" autocomplete="family-name" style="{{ $fieldStyle }}">
  </label>
  <label>{{ __('subscription_forms.public.first_name') }}
    <input type="text" name="first_name" autocomplete="given-name" style="{{ $fieldStyle }}">
  </label>
<?php endif; ?>
<?php foreach ($form->customFields as $field): ?>
  <label>{{ $field->label }}
    <input type="{{ $field->type->inputType() }}"<?php if ($field->type === \App\Enums\CustomFieldType::Number): ?> step="any"<?php endif; ?> name="fields[{{ $field->key }}]" style="{{ $fieldStyle }}">
  </label>
<?php endforeach; ?>
  <div style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;" aria-hidden="true">
    <label>{{ __('subscription_forms.public.honeypot') }} <input type="text" name="{{ $honeypotField }}" tabindex="-1" autocomplete="off"></label>
  </div>
<?php if ($privacyPolicyUrl): ?>
  <label style="display:flex;gap:8px;align-items:flex-start;">
    <input type="checkbox" name="privacy" value="1" required style="margin-top:3px;">
    <span>{!! __('subscription_forms.public.privacy_consent', ['link' => '<a href="'.e($privacyPolicyUrl).'" target="_blank" rel="noopener noreferrer">'.e(__('subscription_forms.public.privacy_policy_link')).'</a>']) !!}</span>
  </label>
<?php endif; ?>
<?php if ($form->requires_captcha): ?>
  <input type="hidden" name="{{ \App\Actions\ProofOfWorkCaptcha::FIELD }}" value="">
<?php endif; ?>
  <button type="submit" style="padding:10px 16px;border:0;border-radius:6px;background:#8b5cf6;color:#fff;font:inherit;font-weight:600;cursor:pointer;">{{ $form->button_label }}</button>
</form>
<?php if ($form->requires_captcha): ?>
<script src="{{ asset('captcha.js').'?v='.config('app.version') }}" defer></script>
<?php endif; ?>
