<?php

use App\Concerns\EditsEmailContent;
use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Livewire\Toast;
use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\ReusableBlock;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use EditsEmailContent;
    use WithFileUploads;

    public ReusableBlock $reusableBlock;

    public string $name = '';

    public function mount(ReusableBlock $reusableBlock): void
    {
        $this->reusableBlock = $reusableBlock;
        $this->format = EmailFormat::Blocks->value;
        $this->fillFromBlock();

        Head::title($reusableBlock->name.' – '.__('content.blocks.meta.title'));
    }

    #[Computed]
    public function isEditable(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsUpdate->value);
    }

    #[Computed]
    public function isDirty(): bool
    {
        return $this->name !== $this->reusableBlock->name
            || $this->blocks !== $this->blocksWithIds($this->reusableBlock->blocks);
    }

    /**
     * The blocks as they look in an email (in the default layout), with made-up data in the merge tags.
     */
    #[Computed]
    public function previewDocument(): string
    {
        return CampaignMail::previewDocument($this->draftEmail());
    }

    /**
     * The format of a reusable block is always the blocks.
     */
    public function setFormat(string $format): void {}

    public function save(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->name = trim($this->name);
        $this->format = EmailFormat::Blocks->value;

        [$rules, $attributes] = $this->contentRules();

        $this->validate(
            ['name' => ['required', 'string', 'max:255'], ...$rules],
            attributes: ['name' => __('content.blocks.name'), ...$attributes],
        );

        $this->reusableBlock->update(['name' => $this->name, 'blocks' => $this->normalizedBlocks()]);

        $this->fillFromBlock();

        Toast::success(__('content.blocks.messages.saved'));
    }

    private function fillFromBlock(): void
    {
        $this->name = $this->reusableBlock->name;
        $this->blocks = $this->blocksWithIds($this->reusableBlock->blocks);

        unset($this->isDirty);
    }

    protected function draftEmail(): CampaignEmail
    {
        return new CampaignEmail(['subject' => $this->name, 'format' => EmailFormat::Blocks, 'blocks' => $this->blocks]);
    }
};
?>

@php
    $editable = $this->isEditable;
@endphp

<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('reusable-blocks.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('content.blocks.back') }}
        </a>

        <div class="mt-4 flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.blocks.heading') }}</p>
                <h1 class="truncate text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ $reusableBlock->name }}</h1>
            </div>

            @if ($editable)
                <div class="flex items-center gap-3">
                    @if ($this->isDirty)
                        <span class="text-sm text-amber-600 dark:text-amber-400" data-test="unsaved-changes">{{ __('campaigns.editor.unsaved') }}</span>
                    @endif
                    <x-button variant="primary" icon="check" wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ __('content.save') }}</x-button>
                </div>
            @endif
        </div>

        <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.blocks.editor_help') }}</p>

        @unless ($editable)
            <div class="mt-4 flex items-start gap-3 rounded-lg border border-neutral-200 bg-neutral-50 px-4 py-3 text-sm text-neutral-700 dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-300" data-test="editor-locked">
                <x-icon.lock-closed class="mt-0.5 size-4 shrink-0" />
                <p>{{ __('content.read_only') }}</p>
            </div>
        @endunless
    </div>

    <div class="grid items-start gap-6 xl:grid-cols-2">
        <div class="flex min-w-0 flex-col gap-6">
            <x-card>
                <div class="space-y-2">
                    <x-input name="name" wire:model.live.debounce.500ms="name" :label="__('content.blocks.name')" :disabled="! $editable" required />
                    @error('name')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </x-card>

            <x-email-editor.content
                :format="\App\Enums\EmailFormat::Blocks"
                :blocks="$blocks"
                :editable="$editable"
                :reusable-blocks="$this->reusableBlocks->reject(fn ($other) => $other->is($reusableBlock))"
                :new-block-prefix="$this::NEW_BLOCK_PREFIX"
                :reusable-block-prefix="$this::REUSABLE_BLOCK_PREFIX"
                :block-segments="$blocks === [] ? collect() : $this->blockSegments"
                :can-save-reusable-blocks="false"
            />
        </div>

        <x-email-editor.preview :document="$this->previewDocument" />
    </div>

    <x-email-editor.modals :editable="$editable" :library-images="$this->libraryImages" :library-search="$librarySearch" :can-save-reusable-blocks="false" />
</div>
