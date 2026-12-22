{{--
    Set "fixed" for a dropdown inside a scrolling box (e.g. a table), whose edges would cut the panel off: the panel is
    then placed on the screen next to the trigger, above it when there is no room below, and closes on scroll.

    Usage:
    <x-dropdown align="end">
        <x-slot:trigger class="...">Open</x-slot:trigger>

        <x-dropdown.item icon="cog-6-tooth" :href="route('profile.edit')">Settings</x-dropdown.item>
        <x-dropdown.separator />
        <x-dropdown.item icon="arrow-right-start-on-rectangle" variant="danger">Log out</x-dropdown.item>
    </x-dropdown>
--}}
@props([
    'align' => 'start',
    'position' => 'bottom',
    'width' => 'w-56',
    'fixed' => false,
])

@php
    $alignmentClasses = $align === 'end' ? 'end-0 origin-top-right' : 'start-0 origin-top-left';
    $positionClasses = $position === 'top' ? 'bottom-full mb-2' : 'top-full mt-2';
    $panelPlacement = $fixed ? 'fixed' : "absolute {$alignmentClasses} {$positionClasses}";

    $triggerClasses = 'inline-flex cursor-pointer items-center gap-2 rounded-lg focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent';
@endphp

<div
    {{ $attributes->merge(['class' => 'relative']) }}
    x-data="{
        isOpen: false,
        open() {
            this.isOpen = true;
            this.$nextTick(() => {
                @if ($fixed) this.place(); @endif
                this.$focus.within(this.$refs.panel).first();
            });
        },
        @if ($fixed)
        place() {
            const trigger = this.$refs.trigger.getBoundingClientRect();
            const panel = this.$refs.panel;
            const fitsBelow = trigger.bottom + 8 + panel.offsetHeight <= window.innerHeight;

            panel.style.top = fitsBelow ? (trigger.bottom + 8) + 'px' : Math.max(8, trigger.top - 8 - panel.offsetHeight) + 'px';
            panel.style.left = @js($align === 'end') ? Math.max(8, trigger.right - panel.offsetWidth) + 'px' : trigger.left + 'px';
        },
        @endif
        close(shouldFocusTrigger = true) {
            if (! this.isOpen) {
                return;
            }

            this.isOpen = false;

            if (shouldFocusTrigger) {
                this.$refs.trigger.focus();
            }
        },
        toggle() {
            this.isOpen ? this.close() : this.open();
        },
    }"
    x-id="['dropdown-panel']"
    x-on:click.outside="close(false)"
    x-on:keydown.escape.stop="close()"
    @if ($fixed) x-on:scroll.window.passive="close(false)" x-on:resize.window="close(false)" @endif
    x-on:focusin.window="! $root.contains($event.target) && close(false)"
>
    <button
        type="button"
        x-ref="trigger"
        x-on:click="toggle()"
        x-bind:aria-expanded="isOpen.toString()"
        x-bind:aria-controls="$id('dropdown-panel')"
        aria-haspopup="menu"
        aria-expanded="false"
        {{ $trigger->attributes->class($triggerClasses) }}
    >
        {{ $trigger }}
    </button>

    <div
        x-ref="panel"
        x-show="isOpen"
        x-transition:enter="transition duration-100 ease-out"
        x-transition:enter-start="scale-95 opacity-0"
        x-transition:enter-end="scale-100 opacity-100"
        x-transition:leave="transition duration-75 ease-in"
        x-transition:leave-start="scale-100 opacity-100"
        x-transition:leave-end="scale-95 opacity-0"
        x-bind:id="$id('dropdown-panel')"
        x-on:keydown.down.prevent="$focus.within($refs.panel).wrap().next()"
        x-on:keydown.up.prevent="$focus.within($refs.panel).wrap().previous()"
        x-on:keydown.home.prevent="$focus.within($refs.panel).first()"
        x-on:keydown.end.prevent="$focus.within($refs.panel).last()"
        role="menu"
        style="display: none"
        class="z-50 {{ $width }} {{ $panelPlacement }} rounded-xl border border-neutral-200 bg-white p-1 shadow-lg dark:border-neutral-800 dark:bg-neutral-900"
    >
        {{ $slot }}
    </div>
</div>
