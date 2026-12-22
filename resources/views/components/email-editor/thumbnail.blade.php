{{--
    A small, not interactive picture of an email for the lists of the content library: the rendered email in a sandboxed
    frame, drawn at a quarter of its width and cut off at the bottom.

    <x-email-editor.thumbnail :document="$html" />
--}}
@props([
    'document',
])

<div {{ $attributes->merge(['class' => 'pointer-events-none relative h-48 overflow-hidden bg-neutral-100 dark:bg-neutral-900']) }} aria-hidden="true">
    <iframe
        title=""
        sandbox=""
        loading="lazy"
        tabindex="-1"
        srcdoc="{{ $document }}"
        class="absolute start-0 top-0 h-[768px] w-[400%] origin-top-left scale-25 border-0 bg-white"
    ></iframe>
</div>
