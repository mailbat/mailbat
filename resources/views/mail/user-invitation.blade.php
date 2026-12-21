<x-mail::message>
# {{ __('invitations.mail.heading', ['site' => $site]) }}

{{ __('invitations.mail.body', ['name' => $user->name, 'inviter' => $invitedBy, 'site' => $site]) }}

<x-mail::button :url="$invitationUrl">
{{ __('invitations.mail.button') }}
</x-mail::button>

{{ __('invitations.mail.expiry', ['days' => $linkLifetimeInDays]) }}

{{ __('invitations.mail.ignore') }}
</x-mail::message>
