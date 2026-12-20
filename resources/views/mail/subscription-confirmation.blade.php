<x-mail::message>
# {{ __('subscriptions.mail.heading') }}

{{ __('subscriptions.mail.body', ['list' => $mailingList->name]) }}

<x-mail::button :url="$confirmationUrl">
{{ __('subscriptions.mail.button') }}
</x-mail::button>

{{ __('subscriptions.mail.expiry', ['days' => $linkLifetimeInDays]) }}

{{ __('subscriptions.mail.ignore') }}
</x-mail::message>
