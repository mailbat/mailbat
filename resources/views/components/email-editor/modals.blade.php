{{--
    The dialogs of the content editor (see App\Concerns\EditsEmailContent): the image library, and saving blocks as a
    reusable block.

    <x-email-editor.modals :editable="$editable" :library-images="$this->libraryImages" :library-search="$librarySearch" />
--}}
@props([
    'editable' => true,
    'libraryImages' => collect(),
    'librarySearch' => '',
    'canSaveReusableBlocks' => true,
])

@if ($editable)
    <x-modal name="image-library" :heading="__('images.picker.heading')" max-width="max-w-4xl">
        <div class="flex flex-col gap-4 pt-2">
            <x-input
                type="search"
                name="librarySearch"
                icon="magnifying-glass"
                wire:model.live.debounce.300ms="librarySearch"
                :placeholder="__('images.search')"
                :aria-label="__('images.search')"
            />

            @if ($this->libraryImages->isEmpty())
                <p class="py-10 text-center text-sm text-neutral-500 dark:text-neutral-400">{{ $librarySearch === '' ? __('images.empty') : __('images.no_results') }}</p>
            @else
                <div class="grid max-h-[60vh] grid-cols-2 gap-3 overflow-y-auto sm:grid-cols-3 lg:grid-cols-4" data-test="image-picker">
                    @foreach ($this->libraryImages as $image)
                        <button
                            type="button"
                            wire:key="library-image-{{ $image->id }}"
                            wire:click="pickImage({{ $image->id }})"
                            class="group flex cursor-pointer flex-col overflow-hidden rounded-lg border border-neutral-200 text-start transition-colors hover:border-accent focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent dark:border-neutral-700"
                        >
                            <span class="flex aspect-[4/3] items-center justify-center bg-neutral-100 dark:bg-neutral-800">
                                <img src="{{ $image->url() }}" alt="{{ $image->name }}" loading="lazy" class="max-h-full max-w-full object-contain">
                            </span>
                            <span class="truncate px-2 py-1.5 text-xs font-medium text-neutral-700 group-hover:text-accent-content dark:text-neutral-300">{{ $image->name }}</span>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>

        <x-slot:footer>
            <x-button :href="route('images.index')" target="_blank" variant="ghost" icon="photo">{{ __('images.manage') }}</x-button>
            <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
        </x-slot:footer>
    </x-modal>
@endif

@if ($editable && $canSaveReusableBlocks)
    <x-modal name="save-reusable-block" :heading="__('content.blocks.save_heading')">
        <form id="save-reusable-block-form" wire:submit="saveAsReusableBlock" class="flex flex-col gap-4 pt-2">
            <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('content.blocks.save_description') }}</p>
            <div class="space-y-2">
                <x-input id="reusable-block-name" name="reusableBlockName" wire:model="reusableBlockName" :label="__('content.blocks.name')" :placeholder="__('content.blocks.name_placeholder')" required />
                @error('reusableBlockName')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
                @error('blocks.*')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>
        </form>

        <x-slot:footer>
            <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
            <x-button type="submit" form="save-reusable-block-form" variant="primary" wire:loading.attr="disabled" wire:target="saveAsReusableBlock">{{ __('content.blocks.save') }}</x-button>
        </x-slot:footer>
    </x-modal>
@endif
