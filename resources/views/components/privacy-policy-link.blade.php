{{--
    Usage:
    <x-privacy-policy-link />

    A link to the privacy policy set on the system settings page, for the public subscription pages. Renders nothing
    while no address is set.
--}}
@php
    $privacyPolicyUrl = \App\Models\Setting::getValue(\App\Enums\SettingField::SitePrivacyPolicyUrl->value);
@endphp

@if (filled($privacyPolicyUrl))
    <p {{ $attributes->merge(['class' => 'text-center text-xs text-neutral-500 dark:text-neutral-400']) }}>
        <a href="{{ $privacyPolicyUrl }}" target="_blank" rel="noopener noreferrer" class="underline hover:text-neutral-900 dark:hover:text-neutral-100" data-test="privacy-policy-link">{{ __('subscriptions.privacy_policy') }}</a>
    </p>
@endif
