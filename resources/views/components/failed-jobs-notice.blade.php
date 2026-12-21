{{--
    A warning for those who may manage the settings, shown on every page while there are failed queue jobs.
--}}
@can(\App\Enums\Permission::SettingsView->value)
    @unless (request()->routeIs('failed-jobs.*'))
        @php($failedJobCount = \Illuminate\Support\Facades\DB::table('failed_jobs')->count())

        @if ($failedJobCount > 0)
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300" role="alert" data-test="failed-jobs-notice">
                <x-icon.exclamation-triangle class="size-5 shrink-0" />
                <span>{{ trans_choice('failed_jobs.notice', $failedJobCount, ['count' => $failedJobCount]) }}</span>
                <a href="{{ route('failed-jobs.index') }}" class="font-medium underline" wire:navigate>{{ __('failed_jobs.notice_link') }}</a>
            </div>
        @endif
    @endunless
@endcan
