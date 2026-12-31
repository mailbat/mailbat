@if ($webViewUrl)
{!! __('campaigns.web_view.text') !!} {!! $webViewUrl !!}

@endif
{!! $contentText !!}

--
{!! __('subscriptions.unsubscribe.mail.reason') !!} {!! __('subscriptions.unsubscribe.mail.link') !!} {!! $unsubscribeUrl !!}
{!! __('subscriptions.preferences.mail.link') !!}: {!! $preferencesUrl !!}
@if ($senderDetails !== [])

{!! implode("\n", $senderDetails) !!}
@endif
