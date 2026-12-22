{{--
    The content editor of the email editing pages (see App\Concerns\EditsEmailContent): the written content, or the
    palette and the canvas of the drag and drop editor.

    <x-email-editor.content :format="$currentFormat" :blocks="$blocks" :editable="$editable" :reusable-blocks="$this->reusableBlocks" :new-block-prefix="$this::NEW_BLOCK_PREFIX" :reusable-block-prefix="$this::REUSABLE_BLOCK_PREFIX" />
--}}
@props([
    'format',
    'blocks' => [],
    'editable' => true,
    'reusableBlocks' => collect(),
    'newBlockPrefix',
    'reusableBlockPrefix',
    'canSaveReusableBlocks' => true,
])

@php
    $textareaClasses = 'block w-full rounded-lg border border-neutral-200 bg-transparent px-4 py-3 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden disabled:cursor-not-allowed disabled:opacity-60 dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600';
    $fieldClasses = 'block w-full rounded-lg border border-neutral-200 bg-transparent px-3 py-2 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden disabled:cursor-not-allowed disabled:opacity-60 dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600';
    $labelClasses = 'mb-1 block text-xs font-medium text-neutral-600 dark:text-neutral-400';
    // The native arrow of a select sits against the border in some browsers (Safari, Chrome on macOS): it is hidden
    // and drawn as an icon instead, as in the x-select component.
    $selectClasses = $fieldClasses.' cursor-pointer appearance-none pe-9 dark:[color-scheme:dark]';
    $selectIconClasses = 'pointer-events-none absolute inset-y-0 end-3 my-auto size-4 text-neutral-400 dark:text-neutral-500';
@endphp
@php
    $currentFormat = $format;
    // The site logo can be put into an image block by its tag; the editor shows the logo itself.
    $hasLogo = $currentFormat === \App\Enums\EmailFormat::Blocks && \App\Models\Setting::hasLogo(\App\Enums\LogoVariant::Light);
@endphp

@if ($currentFormat->isWritten())
    <x-card>
        <label for="body" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('campaigns.email.body') }}</label>
        <textarea
            id="body"
            name="body"
            rows="22"
            spellcheck="{{ $currentFormat === \App\Enums\EmailFormat::Html ? 'false' : 'true' }}"
            wire:model.live.debounce.600ms="body"
            placeholder="{{ __('campaigns.editor.placeholders.'.$currentFormat->value) }}"
            @disabled(! $editable)
            @class([$textareaClasses, 'font-mono' => $currentFormat !== \App\Enums\EmailFormat::Text])
        ></textarea>
        @error('body')
            <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
        @enderror
    </x-card>
@else
    {{-- Palette: drag an item into the canvas, or click it to add it at the end --}}
    @if ($editable)
        <x-card :heading="__('campaigns.blocks.palette')" :description="__('campaigns.blocks.palette_help')">
            <div class="flex flex-wrap gap-2" wire:sort="dropInPalette" wire:sort:group="email-blocks" data-test="block-palette">
                @foreach (\App\Enums\EmailBlockType::cases() as $blockType)
                    <div wire:key="palette-{{ $blockType->value }}" wire:sort:item="{{ $newBlockPrefix.$blockType->value }}">
                        <button
                            type="button"
                            wire:sort:handle
                            wire:click="addBlock('{{ $blockType->value }}')"
                            class="inline-flex cursor-grab items-center gap-2 rounded-lg border border-dashed border-neutral-300 px-3 py-2 text-sm text-neutral-700 transition-colors hover:border-accent hover:bg-accent/5 hover:text-accent-content active:cursor-grabbing dark:border-neutral-700 dark:text-neutral-300"
                        >
                            <x-icon :name="$blockType->icon()" class="size-4" />
                            {{ $blockType->label() }}
                        </button>
                    </div>
                @endforeach
            </div>

            <div class="mt-5 border-t border-neutral-200 pt-4 dark:border-neutral-800" data-test="reusable-block-palette">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <p class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('content.blocks.palette') }}</p>
                    <a href="{{ route('reusable-blocks.index') }}" wire:navigate class="text-xs text-neutral-500 hover:text-accent-content hover:underline dark:text-neutral-400">{{ __('content.blocks.manage') }}</a>
                </div>

                @if ($reusableBlocks->isEmpty())
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('content.blocks.palette_empty') }}</p>
                @else
                    {{-- A group of its own, so the reusable blocks can be dragged into the canvas too. --}}
                    <div class="flex flex-wrap gap-2" wire:sort="dropInPalette" wire:sort:group="email-blocks">
                        @foreach ($reusableBlocks as $reusableBlock)
                            <div wire:key="palette-reusable-{{ $reusableBlock->id }}" wire:sort:item="{{ $reusableBlockPrefix.$reusableBlock->id }}">
                                <button
                                    type="button"
                                    wire:sort:handle
                                    wire:click="insertReusableBlock({{ $reusableBlock->id }})"
                                    class="inline-flex cursor-grab items-center gap-2 rounded-lg border border-dashed border-accent/40 bg-accent/5 px-3 py-2 text-sm text-accent-content transition-colors hover:border-accent active:cursor-grabbing"
                                    title="{{ trans_choice('content.blocks.block_count', count($reusableBlock->blocks), ['count' => count($reusableBlock->blocks)]) }}"
                                    data-test="insert-reusable-block"
                                >
                                    <x-icon.squares-plus class="size-4" />
                                    {{ $reusableBlock->name }}
                                </button>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </x-card>
    @endif

    {{-- Canvas --}}
    <div
        class="flex min-h-40 flex-col gap-3 rounded-xl border-2 border-dashed border-neutral-200 p-3 dark:border-neutral-800"
        @if ($editable) wire:sort="sortBlock" wire:sort:group="email-blocks" @endif
        data-test="block-canvas"
    >
        @forelse ($blocks as $index => $block)
            @php
                $blockType = \App\Enums\EmailBlockType::tryFrom($block['type'] ?? '') ?? \App\Enums\EmailBlockType::Text;
                $field = "blocks.$index";
            @endphp
            <div wire:key="block-{{ $block['id'] }}" wire:sort:item="{{ $block['id'] }}" class="rounded-lg border border-neutral-200 bg-white shadow-xs dark:border-neutral-800 dark:bg-neutral-900">
                <div class="flex items-center gap-2 border-b border-neutral-100 px-3 py-2 dark:border-neutral-800">
                    @if ($editable)
                        <span wire:sort:handle class="cursor-grab p-1 text-neutral-400 active:cursor-grabbing" title="{{ __('campaigns.blocks.drag') }}">
                            <x-icon.bars-2 class="size-4" />
                        </span>
                    @endif
                    <x-icon :name="$blockType->icon()" class="size-4 text-neutral-500" />
                    <span class="flex-1 text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ $blockType->label() }}</span>

                    @if ($editable)
                        <div class="flex items-center gap-0.5" wire:sort:ignore>
                            <x-button size="sm" variant="ghost" icon="chevron-up" wire:click="moveBlock('{{ $block['id'] }}', -1)" :disabled="$loop->first" :aria-label="__('campaigns.timeline.move_up')" :title="__('campaigns.timeline.move_up')" />
                            <x-button size="sm" variant="ghost" icon="chevron-down" wire:click="moveBlock('{{ $block['id'] }}', 1)" :disabled="$loop->last" :aria-label="__('campaigns.timeline.move_down')" :title="__('campaigns.timeline.move_down')" />
                            <x-button size="sm" variant="ghost" icon="document-duplicate" wire:click="duplicateBlock('{{ $block['id'] }}')" :aria-label="__('campaigns.blocks.duplicate')" :title="__('campaigns.blocks.duplicate')" />
                            @if ($canSaveReusableBlocks)
                                <x-button size="sm" variant="ghost" icon="squares-plus" wire:click="openReusableBlockDialog('{{ $block['id'] }}')" :aria-label="__('content.blocks.save_block')" :title="__('content.blocks.save_block')" data-test="save-reusable-block" />
                            @endif
                            <x-button size="sm" variant="ghost" icon="trash" class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!" wire:click="removeBlock('{{ $block['id'] }}')" :aria-label="__('campaigns.blocks.remove')" :title="__('campaigns.blocks.remove')" />
                        </div>
                    @endif
                </div>

                @if ($blockType !== \App\Enums\EmailBlockType::Divider)
                    <div class="grid gap-3 p-3 sm:grid-cols-6" wire:sort:ignore>
                        @switch ($blockType)
                            @case (\App\Enums\EmailBlockType::Heading)
                                <div class="sm:col-span-6">
                                    <label for="{{ $field }}.text" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.text') }}</label>
                                    <input id="{{ $field }}.text" type="text" wire:model.live.debounce.500ms="{{ $field }}.text" class="{{ $fieldClasses }}" @disabled(! $editable)>
                                </div>
                                <div class="sm:col-span-3">
                                    <label for="{{ $field }}.level" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.level') }}</label>
                                    <div class="relative">
                                        <select id="{{ $field }}.level" wire:model.live="{{ $field }}.level" class="{{ $selectClasses }}" @disabled(! $editable)>
                                            <option value="1">{{ __('campaigns.blocks.levels.1') }}</option>
                                            <option value="2">{{ __('campaigns.blocks.levels.2') }}</option>
                                        </select>
                                        <x-icon.chevron-down class="{{ $selectIconClasses }}" />
                                    </div>
                                </div>
                                @break
                            @case (\App\Enums\EmailBlockType::Text)
                                <div class="sm:col-span-6">
                                    <label for="{{ $field }}.text" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.text') }}</label>
                                    <textarea id="{{ $field }}.text" rows="4" wire:model.live.debounce.600ms="{{ $field }}.text" class="{{ $fieldClasses }}" @disabled(! $editable)></textarea>
                                    <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.blocks.text_help') }}</p>
                                </div>
                                @break
                            @case (\App\Enums\EmailBlockType::Button)
                                <div class="sm:col-span-3">
                                    <label for="{{ $field }}.label" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.label') }}</label>
                                    <input id="{{ $field }}.label" type="text" wire:model.live.debounce.500ms="{{ $field }}.label" class="{{ $fieldClasses }}" @disabled(! $editable)>
                                </div>
                                <div class="sm:col-span-3">
                                    <label for="{{ $field }}.url" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.url') }}</label>
                                    <input id="{{ $field }}.url" type="url" wire:model.live.debounce.500ms="{{ $field }}.url" class="{{ $fieldClasses }}" placeholder="https://" @disabled(! $editable)>
                                </div>
                                @break
                            @case (\App\Enums\EmailBlockType::Image)
                                @php
                                    $upload = 'imageUploads.'.$block['id'];
                                    $accept = implode(',', array_map(fn (string $type): string => '.'.$type, \App\Models\EmailImage::TYPES));
                                @endphp
                                <div class="sm:col-span-6">
                                    <p class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.image') }}</p>
                                    <div
                                        @if ($editable)
                                            x-data="{ dragging: false, uploading: false, progress: 0 }"
                                            x-on:dragover.prevent="dragging = $event.dataTransfer.types.includes('Files')"
                                            x-on:dragleave="dragging = false"
                                            x-on:drop.prevent="
                                                dragging = false;
                                                if ($event.dataTransfer.files.length) {
                                                    uploading = true;
                                                    progress = 0;
                                                    $wire.$upload('{{ $upload }}', $event.dataTransfer.files[0], () => uploading = false, () => uploading = false, (event) => progress = event.detail.progress);
                                                }
                                            "
                                            x-on:livewire-upload-start="uploading = true; progress = 0"
                                            x-on:livewire-upload-finish="uploading = false"
                                            x-on:livewire-upload-error="uploading = false"
                                            x-on:livewire-upload-cancel="uploading = false"
                                            x-on:livewire-upload-progress="progress = $event.detail.progress"
                                            x-bind:class="dragging && 'border-accent! bg-accent/5'"
                                        @endif
                                        class="flex flex-col items-center gap-3 rounded-lg border-2 border-dashed border-neutral-200 px-4 py-5 text-center transition-colors dark:border-neutral-700"
                                        data-test="image-dropzone"
                                    >
                                        @if ($editable)
                                            <input type="file" x-ref="file" wire:model="{{ $upload }}" accept="{{ $accept }}" class="hidden">
                                        @endif
                                        @if (filled($block['src'] ?? null))
                                            <img src="{{ \App\Mail\MergeTags::withSiteValues((string) $block['src']) }}" alt="{{ $block['alt'] ?? '' }}" class="max-h-40 max-w-full rounded-md object-contain">
                                        @else
                                            <x-icon.photo class="size-8 text-neutral-300 dark:text-neutral-600" />
                                        @endif

                                        @if ($editable)
                                            <div x-show="uploading" x-cloak class="flex items-center gap-2 text-sm text-accent-content">
                                                <x-icon.arrow-up-tray class="size-4 animate-pulse" />
                                                {{ __('campaigns.blocks.uploading') }}
                                                <span class="tabular-nums" x-text="progress + '%'"></span>
                                            </div>

                                            <div x-show="! uploading" class="flex flex-col items-center gap-1">
                                                <div class="flex flex-wrap justify-center gap-2">
                                                    <x-button size="sm" icon="arrow-up-tray" type="button" x-on:click="$refs.file.click()">
                                                        {{ filled($block['src'] ?? null) ? __('campaigns.blocks.replace_image') : __('campaigns.blocks.upload_image') }}
                                                    </x-button>
                                                    <x-button size="sm" icon="photo" type="button" wire:click="openImageLibrary('{{ $block['id'] }}')">
                                                        {{ __('campaigns.blocks.pick_image') }}
                                                    </x-button>
                                                    @if ($hasLogo)
                                                        <x-button size="sm" icon="photo" type="button" wire:click="useLogo('{{ $block['id'] }}')" data-test="use-logo">
                                                            {{ __('campaigns.blocks.use_logo') }}
                                                        </x-button>
                                                    @endif
                                                </div>
                                                <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.blocks.upload_help', ['types' => 'JPG, PNG, GIF, WebP', 'size' => \App\Models\EmailImage::MAX_KILOBYTES / 1024]) }}</p>
                                            </div>
                                        @endif
                                    </div>
                                    @error($upload)
                                        <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div class="sm:col-span-6">
                                    <label for="{{ $field }}.src" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.src_or') }}</label>
                                    <input id="{{ $field }}.src" type="text" inputmode="url" wire:model.live.debounce.500ms="{{ $field }}.src" class="{{ $fieldClasses }}" placeholder="https://" @disabled(! $editable)>
                                </div>
                                <div class="sm:col-span-3">
                                    <label for="{{ $field }}.alt" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.alt') }}</label>
                                    <input id="{{ $field }}.alt" type="text" wire:model.live.debounce.500ms="{{ $field }}.alt" class="{{ $fieldClasses }}" @disabled(! $editable)>
                                </div>
                                <div class="sm:col-span-3">
                                    <label for="{{ $field }}.url" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.image_url') }}</label>
                                    <input id="{{ $field }}.url" type="url" wire:model.live.debounce.500ms="{{ $field }}.url" class="{{ $fieldClasses }}" placeholder="https://" @disabled(! $editable)>
                                </div>
                                @break
                            @case (\App\Enums\EmailBlockType::Spacer)
                                <div class="sm:col-span-3">
                                    <label for="{{ $field }}.height" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.height') }}</label>
                                    <input id="{{ $field }}.height" type="number" min="8" max="120" step="4" wire:model.live.debounce.500ms="{{ $field }}.height" class="{{ $fieldClasses }}" @disabled(! $editable)>
                                </div>
                                @break
                        @endswitch

                        @if (array_key_exists('align', $block))
                            <div class="sm:col-span-3">
                                <label for="{{ $field }}.align" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.align') }}</label>
                                <div class="relative">
                                    <select id="{{ $field }}.align" wire:model.live="{{ $field }}.align" class="{{ $selectClasses }}" @disabled(! $editable)>
                                        @foreach (\App\Enums\EmailBlockType::ALIGNMENTS as $alignment)
                                            <option value="{{ $alignment }}">{{ __('campaigns.blocks.alignments.'.$alignment) }}</option>
                                        @endforeach
                                    </select>
                                    <x-icon.chevron-down class="{{ $selectIconClasses }}" />
                                </div>
                            </div>
                        @endif

                        @foreach (array_keys($blockType->rules()) as $setting)
                            @error("$field.$setting")
                                <p class="text-sm text-red-600 sm:col-span-6 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        @endforeach
                    </div>
                @endif
            </div>
        @empty
            <div class="flex flex-1 flex-col items-center justify-center gap-1 py-10 text-center" wire:key="canvas-empty">
                <x-icon.squares-plus class="size-6 text-neutral-400" />
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.blocks.empty') }}</p>
            </div>
        @endforelse
    </div>

    @error('blocks')
        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
    @enderror

    @if ($editable && $canSaveReusableBlocks && $blocks !== [])
        <div class="flex justify-end">
            <x-button size="sm" variant="ghost" icon="squares-plus" wire:click="openReusableBlockDialog" data-test="save-all-reusable">
                {{ __('content.blocks.save_all') }}
            </x-button>
        </div>
    @endif
@endif
