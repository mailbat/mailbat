{{--
    The notifications ("toasts") of the application. Put one in the layout, inside @persist so it survives page
    navigation; it listens for the "toast" browser event, which the server sends with App\Livewire\Toast and Alpine
    code sends with $dispatch:

    <x-toast />
    <x-toast position="bottom-right" :duration="8000" />

    PHP:    Toast::success(__('Saved.'));  Toast::danger($text, heading: $heading);  (also warning() and info())
    Alpine: $dispatch('toast', { variant: 'success', text: 'Saved.', heading: null, duration: 5000 })

    "position" is where the toasts appear: top-right (the default), top-left, top-center, bottom-right, bottom-left or
    bottom-center. A toast closes by itself after "duration" milliseconds (0 keeps it until it is closed), and stays
    while the pointer is over it.
--}}
@props([
    'position' => 'top-right',
    'duration' => 5000,
    'max' => 5,
])

@php
    $positionClasses = match ($position) {
        'top-left' => 'top-0 start-0 items-start',
        'top-center' => 'top-0 inset-x-0 mx-auto items-center',
        'bottom-right' => 'bottom-0 end-0 items-end flex-col-reverse',
        'bottom-left' => 'bottom-0 start-0 items-start flex-col-reverse',
        'bottom-center' => 'bottom-0 inset-x-0 mx-auto items-center flex-col-reverse',
        default => 'top-0 end-0 items-end',
    };

    $isCentered = str_ends_with($position, 'center');
    $comesFromTop = str_starts_with($position, 'top');
@endphp

<div
    x-data="{
        toasts: [],
        lastId: 0,
        add(detail) {
            const toast = {
                id: ++this.lastId,
                variant: ['success', 'danger', 'warning', 'info'].includes(detail?.variant) ? detail.variant : 'info',
                heading: detail?.heading || null,
                text: detail?.text || '',
                duration: Number(detail?.duration ?? @js($duration)),
                timer: null,
            };

            if (! toast.heading && ! toast.text) {
                return;
            }

            this.toasts.push(toast);
            this.toasts = this.toasts.slice(-@js($max));
            this.startTimer(toast);
        },
        startTimer(toast) {
            clearTimeout(toast.timer);

            if (toast.duration > 0) {
                toast.timer = setTimeout(() => this.remove(toast.id), toast.duration);
            }
        },
        pauseTimer(toast) {
            clearTimeout(toast.timer);
        },
        remove(id) {
            this.toasts = this.toasts.filter((toast) => toast.id !== id);
        },
    }"
    x-on:toast.window="add($event.detail)"
    {{-- Livewire must not touch the toasts that are on screen when the page around them is rendered again. --}}
    wire:ignore
    data-test="toast-region"
    {{ $attributes->class(['pointer-events-none fixed z-[60] flex w-full max-w-sm flex-col gap-2 p-4', $positionClasses]) }}
>
    <template x-for="toast in toasts" x-bind:key="toast.id">
        <div
            x-transition:enter="transition duration-200 ease-out"
            x-transition:enter-start="{{ $isCentered ? ($comesFromTop ? '-translate-y-2' : 'translate-y-2') : 'translate-x-4' }} opacity-0"
            x-transition:enter-end="translate-x-0 translate-y-0 opacity-100"
            x-transition:leave="transition duration-150 ease-in"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            x-on:mouseenter="pauseTimer(toast)"
            x-on:mouseleave="startTimer(toast)"
            x-bind:role="toast.variant === 'danger' ? 'alert' : 'status'"
            x-bind:data-variant="toast.variant"
            data-test="toast"
            class="pointer-events-auto flex w-full items-start gap-3 rounded-xl border border-neutral-200 bg-white p-4 shadow-lg dark:border-neutral-700 dark:bg-neutral-800"
        >
            <span class="mt-0.5 shrink-0">
                <x-icon.check-circle x-show="toast.variant === 'success'" class="size-5 text-green-600 dark:text-green-400" />
                <x-icon.x-circle x-show="toast.variant === 'danger'" class="size-5 text-red-600 dark:text-red-400" style="display: none" />
                <x-icon.exclamation-triangle x-show="toast.variant === 'warning'" class="size-5 text-amber-500 dark:text-amber-400" style="display: none" />
                <x-icon.information-circle x-show="toast.variant === 'info'" class="size-5 text-sky-500 dark:text-sky-400" style="display: none" />
            </span>

            <div class="min-w-0 flex-1 text-sm">
                <p x-show="toast.heading" x-text="toast.heading" class="font-semibold text-neutral-900 dark:text-neutral-100"></p>
                <p x-show="toast.text" x-text="toast.text" class="break-words text-neutral-700 dark:text-neutral-300" x-bind:class="toast.heading && 'mt-0.5 text-neutral-500 dark:text-neutral-400'"></p>
            </div>

            <button
                type="button"
                x-on:click="remove(toast.id)"
                aria-label="{{ __('Close') }}"
                class="-me-1 -mt-1 shrink-0 cursor-pointer rounded-md p-1 text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-neutral-900 focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent dark:hover:bg-white/10 dark:hover:text-neutral-100"
            >
                <x-icon.x-mark class="size-4" />
            </button>
        </div>
    </template>
</div>
