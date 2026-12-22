{{--
    The format switcher of the email editing pages (see App\Concerns\EditsEmailContent).

    <x-email-editor.format-picker :format="$currentFormat" :editable="$editable" />
--}}
@props([
    'format',
    'editable' => true,
])

@php
    $currentFormat = $format;
@endphp

<div>
    <p class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('campaigns.editor.format') }}</p>
    <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="{{ __('campaigns.editor.format') }}">
        @foreach (\App\Enums\EmailFormat::cases() as $formatOption)
            <button
                type="button"
                role="radio"
                aria-checked="{{ $currentFormat === $formatOption ? 'true' : 'false' }}"
                wire:key="format-{{ $formatOption->value }}"
                wire:click="setFormat('{{ $formatOption->value }}')"
                @disabled(! $editable)
                @class([
                    'flex-auto cursor-pointer rounded-lg border px-3 py-2 text-center text-sm font-medium whitespace-nowrap transition-colors disabled:cursor-not-allowed',
                    'border-accent bg-accent/10 text-accent-content' => $currentFormat === $formatOption,
                    'border-neutral-200 text-neutral-700 hover:bg-neutral-50 disabled:opacity-60 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800' => $currentFormat !== $formatOption,
                ])
            >
                {{ $formatOption->label() }}
            </button>
        @endforeach
    </div>
    <p class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">{{ $currentFormat->description() }}</p>
</div>
