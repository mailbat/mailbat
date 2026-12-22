{{--
    The live preview of the email editing pages: the rendered email in a sandboxed frame, on a desktop or a phone wide
    screen. The subject is shown above it when given.

    <x-email-editor.preview :document="$this->previewDocument" :subject="$subject" />
--}}
@props([
    'document',
    'subject' => null,
    'note' => null,
])

<div class="min-w-0 xl:sticky xl:top-6" x-data="{ mobile: false }">
    <x-card icon="eye" :heading="__('campaigns.editor.preview')" flush>
        <x-slot:actions>
            <div class="flex items-center gap-1">
                <x-button size="sm" variant="ghost" icon="computer-desktop" x-on:click="mobile = false" x-bind:class="! mobile && 'bg-neutral-100 dark:bg-neutral-800'" :aria-label="__('campaigns.editor.desktop')" :title="__('campaigns.editor.desktop')" />
                <x-button size="sm" variant="ghost" icon="device-phone-mobile" x-on:click="mobile = true" x-bind:class="mobile && 'bg-neutral-100 dark:bg-neutral-800'" :aria-label="__('campaigns.editor.mobile')" :title="__('campaigns.editor.mobile')" />
            </div>
        </x-slot:actions>

        @if (! is_null($subject))
            <div class="border-b border-neutral-200 px-5 py-3 text-sm dark:border-neutral-800">
                <span class="text-neutral-500 dark:text-neutral-400">{{ __('campaigns.email.subject') }}:</span>
                <span class="font-medium text-neutral-900 dark:text-neutral-100" data-test="preview-subject">{{ $subject !== '' ? $subject : '–' }}</span>
            </div>
        @endif

        <div class="flex justify-center bg-neutral-100 p-4 dark:bg-neutral-950">
            <iframe
                title="{{ __('campaigns.editor.preview') }}"
                sandbox=""
                srcdoc="{{ $document }}"
                class="h-[70vh] w-full rounded-md bg-white shadow-sm transition-[max-width]"
                x-bind:style="mobile ? 'max-width: 375px' : 'max-width: 100%'"
            ></iframe>
        </div>

        @if ($note)
            <p class="px-5 py-3 text-xs text-neutral-500 dark:text-neutral-400">{{ $note }}</p>
        @endif
    </x-card>
</div>
