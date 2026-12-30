@if ($webViewUrl)
{!! __('campaigns.web_view.text') !!} {!! $webViewUrl !!}

@endif
{!! $contentText !!}

--
{!! __('subscriptions.unsubscribe.mail.reason') !!} {!! __('subscriptions.unsubscribe.mail.link') !!} {!! $unsubscribeUrl !!}
@if ($senderDetails !== [])

{!! implode("\n", $senderDetails) !!}
@endif
