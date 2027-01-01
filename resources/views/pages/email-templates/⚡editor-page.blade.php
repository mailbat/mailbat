<?php

use App\Concerns\EditsEmailContent;
use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Livewire\Toast;
use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\EmailTemplate;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use EditsEmailContent;
    use WithFileUploads;

    public EmailTemplate $emailTemplate;

    public string $name = '';

    public string $description = '';

    /**
     * The subject the emails made from the template get; empty: they keep their own.
     */
    public string $subject = '';

    public function mount(EmailTemplate $emailTemplate): void
    {
        $this->emailTemplate = $emailTemplate;
        $this->fillFromTemplate();

        Head::title($emailTemplate->name.' – '.__('content.templates.meta.title'));
    }

    #[Computed]
    public function isEditable(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsUpdate->value);
    }

    #[Computed]
    public function isDirty(): bool
    {
        return $this->name !== $this->emailTemplate->name
            || $this->description !== (string) $this->emailTemplate->description
            || $this->subject !== (string) $this->emailTemplate->subject
            || $this->format !== $this->emailTemplate->format->value
            || $this->body !== $this->emailTemplate->body
            || $this->emailLayoutId !== $this->emailTemplate->email_layout_id
            || $this->blocks !== $this->blocksWithIds($this->emailTemplate->blocks);
    }

    /**
     * The template as the emails made from it look, with made-up data in the merge tags.
     */
    #[Computed]
    public function previewDocument(): string
    {
        return CampaignMail::previewDocument($this->draftEmail());
    }

    #[Computed]
    public function previewSubject(): string
    {
        return CampaignMail::preview($this->draftEmail())->mergeTags()->inText($this->subject);
    }

    public function save(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->name = trim($this->name);
        $this->description = trim($this->description);
        $this->subject = trim($this->subject);

        [$rules, $attributes] = $this->contentRules();

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'subject' => ['nullable', 'string', 'max:255'],
            ...$rules,
        ], attributes: [
            'name' => __('content.templates.name'),
            'description' => __('content.templates.description'),
            'subject' => __('campaigns.email.subject'),
            ...$attributes,
        ]);

        $this->emailTemplate->update([
            'name' => $this->name,
            'description' => $this->description === '' ? null : $this->description,
            'subject' => $this->subject === '' ? null : $this->subject,
            'format' => EmailFormat::from($this->format),
            'body' => $this->body,
            'blocks' => $this->blocks === [] ? null : $this->normalizedBlocks(),
            'email_layout_id' => $this->emailLayoutId,
        ]);

        $this->fillFromTemplate();

        Toast::success(__('content.templates.messages.saved'));
    }

    private function fillFromTemplate(): void
    {
        $this->name = $this->emailTemplate->name;
        $this->description = (string) $this->emailTemplate->description;
        $this->subject = (string) $this->emailTemplate->subject;
        $this->format = $this->emailTemplate->format->value;
        $this->body = $this->emailTemplate->body;
        $this->blocks = $this->blocksWithIds($this->emailTemplate->blocks);
        $this->emailLayoutId = $this->emailTemplate->email_layout_id;

        unset($this->isDirty);
    }

    protected function draftEmail(): CampaignEmail
    {
        $draft = new CampaignEmail([
            'subject' => $this->subject,
            'format' => EmailFormat::tryFrom($this->format) ?? EmailFormat::Markdown,
            'body' => $this->body,
            'blocks' => $this->blocks,
            'email_layout_id' => $this->emailLayoutId,
        ]);
        $draft->setRelation('layout', $this->draftLayout());

        return $draft;
    }
};
?>

@php
    $currentFormat = \App\Enums\EmailFormat::tryFrom($format) ?? \App\Enums\EmailFormat::Markdown;
    $editable = $this->isEditable;
@endphp

<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('email-templates.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('content.templates.back') }}
        </a>

        <div class="mt-4 flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.templates.heading') }}</p>
                <h1 class="truncate text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ $emailTemplate->name }}</h1>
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
                <div class="flex flex-col gap-5">
                    <div class="space-y-2">
                        <x-input name="name" wire:model.live.debounce.500ms="name" :label="__('content.templates.name')" :disabled="! $editable" required />
                        @error('name')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="space-y-2">
                        <x-input name="description" wire:model.live.debounce.500ms="description" :label="__('content.templates.description')" :placeholder="__('content.templates.description_placeholder')" :disabled="! $editable" />
                        @error('description')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="space-y-2">
                        <x-input name="subject" wire:model.live.debounce.500ms="subject" :label="__('content.templates.subject')" :placeholder="__('campaigns.email.subject_placeholder')" :disabled="! $editable" />
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('content.templates.subject_help') }}</p>
                        @error('subject')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <x-email-editor.format-picker :format="$currentFormat" :editable="$editable" />

                    <x-email-editor.layout-picker :layouts="$this->layouts" :format="$currentFormat" :editable="$editable" />
                </div>
            </x-card>

            <x-card icon="code-bracket" :heading="__('content.templates.api.heading')" :description="__('content.templates.api.description')" data-test="template-api">
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.templates.api.id') }}</p>
                <code class="mt-1 block break-all rounded-lg bg-neutral-100 px-3 py-2 font-mono text-xs text-neutral-800 select-all dark:bg-neutral-800 dark:text-neutral-200">{{ $emailTemplate->uuid }}</code>
            </x-card>

            <x-email-editor.content
                :format="$currentFormat"
                :blocks="$blocks"
                :editable="$editable"
                :reusable-blocks="$this->reusableBlocks"
                :new-block-prefix="$this::NEW_BLOCK_PREFIX"
                :reusable-block-prefix="$this::REUSABLE_BLOCK_PREFIX"
                :block-segments="$blocks === [] ? collect() : $this->blockSegments"
            />
        </div>

        <x-email-editor.preview
            :document="$this->previewDocument"
            :subject="$subject !== '' ? $this->previewSubject : ''"
            :note="$currentFormat === \App\Enums\EmailFormat::Text ? __('campaigns.editor.text_tracking_note') : __('content.templates.preview_note')"
        />
    </div>

    <x-email-editor.modals :editable="$editable" :library-images="$this->libraryImages" :library-search="$librarySearch" />
</div>
