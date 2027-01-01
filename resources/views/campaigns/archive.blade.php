{{--
    The public archive: the sent emails of the broadcasts put in it, newest first, each linking to its own page.
--}}
@php
    $companyName = trim((string) \App\Models\Setting::getValue(\App\Enums\SettingField::FooterCompanyName->value));
@endphp
<x-layouts::auth width="max-w-2xl">
    <div class="text-center">
        <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('campaigns.archive.heading') }}</h1>
        @if ($companyName !== '')
            <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ $companyName }}</p>
        @endif
    </div>

    @if ($emails->isEmpty())
        <p class="text-center text-sm text-neutral-500 dark:text-neutral-400" data-test="archive-empty">{{ __('campaigns.archive.empty') }}</p>
    @else
        <ul class="divide-y divide-neutral-200 rounded-lg border border-neutral-200 dark:divide-neutral-800 dark:border-neutral-800" data-test="archive-emails">
            @foreach ($emails as $email)
                <li>
                    <a href="{{ route('archive.show', ['campaign' => $email->campaign, 'email' => $email->id]) }}" class="flex flex-col gap-1 px-4 py-3 transition-colors hover:bg-neutral-50 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4 dark:hover:bg-neutral-800/50">
                        <span class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ \App\Mail\CampaignMail::forArchive($email)->envelope()->subject }}</span>
                        <span class="shrink-0 text-xs text-neutral-500 dark:text-neutral-400">{{ $email->dispatched_at->translatedFormat(__('formats.date')) }}</span>
                    </a>
                </li>
            @endforeach
        </ul>

        {{ $emails->links() }}
    @endif
</x-layouts::auth>
