<x-mail::message>
{!! $contentHtml !!}

<x-mail::subcopy>
{{ __('subscriptions.unsubscribe.mail.reason') }} [{{ __('subscriptions.unsubscribe.mail.link') }}]({{ $unsubscribeUrl }})
</x-mail::subcopy>

@if ($openTrackingUrl)
<img src="{{ $openTrackingUrl }}" width="1" height="1" alt="" style="display: block; width: 1px; height: 1px; border: 0;">
@endif
</x-mail::message>
