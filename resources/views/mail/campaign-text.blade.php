{!! $contentText !!}

--
{!! __('subscriptions.unsubscribe.mail.reason') !!} {!! __('subscriptions.unsubscribe.mail.link') !!} {!! $unsubscribeUrl !!}
@if ($senderDetails !== [])

{!! implode("\n", $senderDetails) !!}
@endif
