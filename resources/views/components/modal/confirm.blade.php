{{--
    Asks for confirmation before running a Livewire action of the surrounding component.

    <x-button variant="danger" x-on:click="$dispatch('open-modal', 'delete-subscriber')">Delete</x-button>

    <x-modal.confirm name="delete-subscriber" action="delete" :heading="__('Delete subscriber?')" :confirm-label="__('Delete')">
        This cannot be undone.
    </x-modal.confirm>

    "action" is the Livewire method to call, optionally with arguments: action="delete('{{ $uuid }}')".
    The confirm button shows a loading state until the action finishes, then the modal closes.
--}}
@props([
    'name',
    'action',
    'heading' => null,
    'confirmLabel' => null,
    'cancelLabel' => null,
    'variant' => 'danger',
])

@php
    // "delete" and "delete('abc')" both become a call on $wire, which returns a promise.
    $actionCall = str_contains($action, '(') ? $action : "{$action}()";
@endphp

<x-modal :name="$name" {{ $attributes }}>
    <div class="flex items-start gap-4">
        @if ($variant === 'danger')
            <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-red-100 text-red-600 dark:bg-red-500/15 dark:text-red-400">
                <x-icon.exclamation-triangle class="size-5" />
            </span>
        @endif

        <div class="min-w-0 flex-1">
            @if (! is_null($heading))
                <h2 x-bind:id="$id('modal-heading')" class="text-base font-semibold text-neutral-900 dark:text-neutral-100">{{ $heading }}</h2>
            @endif

            <div @class(['text-sm text-neutral-600 dark:text-neutral-400', 'mt-2' => ! is_null($heading)])>
                {{ $slot }}
            </div>
        </div>
    </div>

    <x-slot:footer x-data="{ isRunning: false }">
        <x-button x-on:click="close()" x-bind:disabled="isRunning">
            {{ $cancelLabel ?? __('Cancel') }}
        </x-button>

        <x-button
            :variant="$variant === 'danger' ? 'danger' : 'primary'"
            x-on:click="isRunning = true; Promise.resolve($wire.{{ $actionCall }}).finally(() => { isRunning = false; close(); })"
            x-bind:disabled="isRunning"
            data-test="confirm-modal-button"
        >
            <svg x-show="isRunning" style="display: none" class="size-4 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4Z"></path>
            </svg>

            {{ $confirmLabel ?? __('Confirm') }}
        </x-button>
    </x-slot:footer>
</x-modal>
