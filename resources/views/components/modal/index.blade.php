{{--
    A dialog opened and closed by browser events carrying its name:

    Alpine:   <button x-on:click="$dispatch('open-modal', 'edit-profile')">Open</button>
    Livewire: $this->dispatch('open-modal', name: 'edit-profile');  (also 'close-modal')

    <x-modal name="edit-profile" :heading="__('Edit profile')">
        ...content...
        <x-slot:footer>...buttons...</x-slot:footer>
    </x-modal>

    Inside, the Alpine method close() closes it. Escape and a click on the backdrop close it too, focus stays inside
    while it is open and the page behind does not scroll.
--}}
@props([
    'name',
    'heading' => null,
    'maxWidth' => 'max-w-lg',
])

<div
    x-data="{
        isOpen: false,
        open() {
            this.isOpen = true;
        },
        close() {
            this.isOpen = false;
        },
        isFor(event) {
            return (event.detail?.name ?? event.detail) === @js($name);
        },
    }"
    x-on:open-modal.window="isFor($event) && open()"
    x-on:close-modal.window="isFor($event) && close()"
    x-on:keydown.escape.window="isOpen && close()"
    x-show="isOpen"
    x-id="['modal-heading']"
    {{-- Livewire re-renders must not reset the open state (the server always renders it closed). --}}
    wire:ignore.self
    style="display: none"
    class="fixed inset-0 z-50 flex items-end justify-center overflow-y-auto p-4 sm:items-center"
    {{ $attributes }}
>
    <div
        x-show="isOpen"
        x-transition:enter="transition duration-150 ease-out"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition duration-100 ease-in"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        x-on:click="close()"
        class="fixed inset-0 bg-black/50 backdrop-blur-xs"
        aria-hidden="true"
    ></div>

    <div
        x-show="isOpen"
        x-trap.noscroll.inert="isOpen"
        x-transition:enter="transition duration-150 ease-out"
        x-transition:enter-start="translate-y-2 scale-95 opacity-0"
        x-transition:enter-end="translate-y-0 scale-100 opacity-100"
        x-transition:leave="transition duration-100 ease-in"
        x-transition:leave-start="translate-y-0 scale-100 opacity-100"
        x-transition:leave-end="translate-y-2 scale-95 opacity-0"
        role="dialog"
        aria-modal="true"
        @if (! is_null($heading)) x-bind:aria-labelledby="$id('modal-heading')" @endif
        class="relative w-full {{ $maxWidth }} overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-xl dark:border-neutral-800 dark:bg-neutral-900"
    >
        <div class="p-6">
            @if (! is_null($heading))
                <h2 x-bind:id="$id('modal-heading')" class="text-base font-semibold text-neutral-900 dark:text-neutral-100">{{ $heading }}</h2>
            @endif

            <div @class(['text-sm text-neutral-600 dark:text-neutral-400', 'mt-2' => ! is_null($heading)])>
                {{ $slot }}
            </div>
        </div>

        @isset($footer)
            <div {{ $footer->attributes->class('flex flex-col-reverse gap-3 border-t border-neutral-200 bg-neutral-50 px-6 py-4 sm:flex-row sm:justify-end dark:border-neutral-800 dark:bg-white/[0.02]') }}>
                {{ $footer }}
            </div>
        @endisset
    </div>
</div>
