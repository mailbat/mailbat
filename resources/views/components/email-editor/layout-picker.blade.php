{{--
    The layout picker of the email editing pages (see App\Concerns\EditsEmailContent). A plain text email, or an HTML
    email written as a whole document, has no layout.

    <x-email-editor.layout-picker :layouts="$this->layouts" :format="$currentFormat" :editable="$editable" />
--}}
@props([
    'layouts',
    'format',
    'editable' => true,
])

@php
    $defaultLayout = $layouts->firstWhere('is_default', true);
@endphp

<div data-test="layout-picker">
    @if ($format === \App\Enums\EmailFormat::Text)
        <p class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('content.layouts.layout') }}</p>
        <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ __('content.layouts.picker.text_has_none') }}</p>
    @else
        <x-select
            id="email-layout"
            name="emailLayoutId"
            wire:model.live="emailLayoutId"
            :label="__('content.layouts.layout')"
            :placeholder="$defaultLayout ? __('content.layouts.picker.default', ['name' => $defaultLayout->name]) : __('content.layouts.picker.theme')"
            :options="$layouts->pluck('name', 'id')->all()"
            :disabled="! $editable"
        />
        <p class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">
            {{ $format === \App\Enums\EmailFormat::Html ? __('content.layouts.picker.html_help') : __('content.layouts.picker.help') }}
            <a href="{{ route('email-layouts.index') }}" wire:navigate class="text-accent-content hover:underline">{{ __('content.layouts.picker.manage') }}</a>
        </p>
        @error('emailLayoutId')
            <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
        @enderror
    @endif
</div>
