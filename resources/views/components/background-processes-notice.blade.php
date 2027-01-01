{{--
    A warning on every page while the scheduler or the queue worker seems to be stopped (see TrackBackgroundProcesses):
    campaigns then do not go out. Those who may manage the settings also get what to check on the server.
--}}
@php
    $backgroundProcesses = app(\App\Actions\TrackBackgroundProcesses::class)->status();
    $stoppedProcesses = collect(['scheduler' => $backgroundProcesses['scheduler'], 'worker' => $backgroundProcesses['worker']])
        ->filter(fn (?array $process): bool => $process !== null && $process['is_stale']);
    $showsServerHelp = auth()->user()?->can(\App\Enums\Permission::SettingsView->value) ?? false;
@endphp

@if ($stoppedProcesses->isNotEmpty())
    <div class="flex items-start gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300" role="alert" data-test="background-processes-notice">
        <x-icon.exclamation-triangle class="mt-0.5 size-5 shrink-0" />
        <div class="flex flex-col gap-1.5">
            @foreach ($stoppedProcesses as $processName => $process)
                <p data-test="stopped-{{ $processName }}">
                    <span class="font-medium">
                        {{ $process['last_seen']
                            ? __('background_processes.'.$processName.'.stopped', ['minutes' => $process['minutes'], 'time' => $process['last_seen']->translatedFormat(__('formats.datetime'))])
                            : __('background_processes.'.$processName.'.never', ['minutes' => $process['minutes']]) }}
                    </span>
                    {{ __('background_processes.'.$processName.'.effect') }}
                    @if ($showsServerHelp)
                        <span class="block opacity-80">{!! __('background_processes.'.$processName.'.help') !!}</span>
                    @else
                        <span class="block opacity-80">{{ __('background_processes.ask_admin') }}</span>
                    @endif
                </p>
            @endforeach
        </div>
    </div>
@endif
