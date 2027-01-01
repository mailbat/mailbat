@if ($webViewUrl)
{!! __('campaigns.web_view.text') !!} {!! $webViewUrl !!}

@endif
{!! $contentText !!}

@if ($unsubscribeUrl || $senderDetails !== [])
--
@endif
@if ($unsubscribeUrl)
{!! __('subscriptions.unsubscribe.mail.reason') !!} {!! __('subscriptions.unsubscribe.mail.link') !!} {!! $unsubscribeUrl !!}
@if ($preferencesUrl)
{!! __('subscriptions.preferences.mail.link') !!}: {!! $preferencesUrl !!}
@endif
@endif
@if ($senderDetails !== [])

{!! implode("\n", $senderDetails) !!}
@endif
