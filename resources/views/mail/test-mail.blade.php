<x-mail::message>
# {{ __('system_settings.test_mail.mail.heading') }}

{{ __('system_settings.test_mail.mail.body', ['site' => $siteName]) }}

{{ __('system_settings.test_mail.mail.details', ['user' => $sentBy, 'time' => $sentAt]) }}

{{ $siteName }}
</x-mail::message>
