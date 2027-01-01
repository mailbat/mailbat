<x-mail::message>
{!! $contentHtml !!}

@if ($unsubscribeUrl || $senderDetails !== [])
<x-mail::subcopy>
@if ($unsubscribeUrl)
{{ __('subscriptions.unsubscribe.mail.reason') }} [{{ __('subscriptions.unsubscribe.mail.link') }}]({{ $unsubscribeUrl }})@if ($preferencesUrl) · [{{ __('subscriptions.preferences.mail.link') }}]({{ $preferencesUrl }})@endif
@endif
@if ($senderDetails !== [])

{{ implode(' · ', $senderDetails) }}
@endif
</x-mail::subcopy>
@endif

@if ($openTrackingUrl)
<img src="{{ $openTrackingUrl }}" width="1" height="1" alt="" style="display: block; width: 1px; height: 1px; border: 0;">
@endif
</x-mail::message>
