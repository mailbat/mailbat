<x-mail::message>
# {{ __('failed_jobs.mail.heading', ['site' => $site]) }}

{{ __('failed_jobs.mail.body') }}

@if ($context)
**{{ __('failed_jobs.mail.context') }}:** {{ $context }}
@endif

**{{ __('failed_jobs.mail.error') }}:** `{{ $exceptionClass }}`

{{ $exceptionMessage }}

<x-mail::button :url="$failedJobsUrl">
{{ __('failed_jobs.mail.button') }}
</x-mail::button>

{{ __('failed_jobs.mail.throttle', ['minutes' => $throttleInMinutes]) }}
</x-mail::message>
