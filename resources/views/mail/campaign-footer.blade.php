{{-- Added to the end of a campaign email written as a whole HTML document, which has no mail theme around it. --}}
<div style="margin: 32px auto 16px; max-width: 570px; padding: 0 16px; font-family: Arial, Helvetica, sans-serif; font-size: 12px; line-height: 1.5; color: #71717a; text-align: center;">
    @if ($unsubscribeUrl)
        {{ __('subscriptions.unsubscribe.mail.reason') }} <a href="{{ $unsubscribeUrl }}" style="color: #71717a; text-decoration: underline;">{{ __('subscriptions.unsubscribe.mail.link') }}</a>
        @if ($preferencesUrl)
            · <a href="{{ $preferencesUrl }}" style="color: #71717a; text-decoration: underline;">{{ __('subscriptions.preferences.mail.link') }}</a>
        @endif
    @endif
    @foreach ($senderDetails as $senderLine)
        @if ($unsubscribeUrl || ! $loop->first)<br>@endif{{ $senderLine }}
    @endforeach
</div>
@if ($openTrackingUrl)
<img src="{{ $openTrackingUrl }}" width="1" height="1" alt="" style="display: block; width: 1px; height: 1px; border: 0;">
@endif
