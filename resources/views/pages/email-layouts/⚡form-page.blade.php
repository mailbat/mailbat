<?php

use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Livewire\Toast;
use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\EmailLayout;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The layout edited; null while a new one is written.
     */
    public ?EmailLayout $emailLayout = null;

    public string $name = '';

    public string $html = '';

    public bool $isDefault = false;

    public function mount(?EmailLayout $emailLayout = null): void
    {
        if ($emailLayout?->exists) {
            $this->emailLayout = $emailLayout;
            $this->name = $emailLayout->name;
            $this->html = $emailLayout->html;
            $this->isDefault = $emailLayout->is_default;
        } else {
            $this->authorize(Permission::CampaignsUpdate->value);

            $this->emailLayout = null;
            $this->html = EmailLayout::starterHtml();
            $this->isDefault = EmailLayout::query()->doesntExist();
        }

        Head::title(($this->emailLayout?->name ?? __('content.layouts.new')).' – '.__('content.layouts.meta.title'));
    }

    #[Computed]
    public function isEditable(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsUpdate->value);
    }

    /**
     * A sample email in the layout as it is written, with made-up data in the merge tags.
     */
    #[Computed]
    public function previewDocument(): string
    {
        $email = new CampaignEmail([
            'subject' => __('content.layouts.sample.subject'),
            'format' => EmailFormat::Markdown,
            'body' => __('content.layouts.sample.body'),
        ]);
        $email->setRelation('layout', new EmailLayout(['name' => $this->name, 'html' => $this->html]));

        return CampaignMail::previewDocument($email);
    }

    public function save(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->name = trim($this->name);

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'html' => ['required', 'string', 'max:200000', function (string $attribute, mixed $value, Closure $fail): void {
                if (! EmailLayout::hasContentTag((string) $value)) {
                    $fail(__('content.layouts.validation.content_tag', ['tag' => EmailLayout::CONTENT_TAG]));
                }
            }],
        ], attributes: [
            'name' => __('content.layouts.name'),
            'html' => __('content.layouts.html'),
        ]);

        $layout = $this->emailLayout ?? new EmailLayout;
        $isNew = ! $layout->exists;
        $layout->fill(['name' => $this->name, 'html' => $this->html])->save();

        if ($this->isDefault && ! $layout->is_default) {
            $layout->makeDefault();
        } elseif (! $this->isDefault && $layout->is_default) {
            $layout->update(['is_default' => false]);
        }

        Toast::success($isNew ? __('content.layouts.messages.created') : __('content.layouts.messages.saved'));

        if ($isNew) {
            $this->redirectRoute('email-layouts.edit', $layout, navigate: true);

            return;
        }

        $this->emailLayout = $layout->refresh();
    }
};
?>

@php
    $editable = $this->isEditable;
@endphp

<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('email-layouts.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('content.layouts.back') }}
        </a>

        <div class="mt-4 flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.layouts.heading') }}</p>
                <h1 class="truncate text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ $emailLayout?->name ?? __('content.layouts.new') }}</h1>
            </div>

            @if ($editable)
                <x-button variant="primary" icon="check" wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ __('content.save') }}</x-button>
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
                        <x-input name="name" wire:model="name" :label="__('content.layouts.name')" :placeholder="__('content.layouts.name_placeholder')" :disabled="! $editable" required />
                        @error('name')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <x-checkbox id="is-default" name="isDefault" wire:model="isDefault" :label="__('content.layouts.is_default')" :disabled="! $editable" />
                        <p class="mt-1 ms-8 text-xs text-neutral-500 dark:text-neutral-400">{{ __('content.layouts.is_default_help') }}</p>
                    </div>
                </div>
            </x-card>

            <x-card>
                <label for="html" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('content.layouts.html') }}</label>
                <textarea
                    id="html"
                    name="html"
                    rows="26"
                    spellcheck="false"
                    wire:model.live.debounce.600ms="html"
                    @disabled(! $editable)
                    class="block w-full rounded-lg border border-neutral-200 bg-transparent px-4 py-3 font-mono text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden disabled:cursor-not-allowed disabled:opacity-60 dark:border-neutral-700 dark:text-neutral-100"
                ></textarea>
                <p class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">{{ __('content.layouts.html_help', ['tag' => \App\Models\EmailLayout::CONTENT_TAG]) }}</p>
                @error('html')
                    <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </x-card>
        </div>

        <x-email-editor.preview :document="$this->previewDocument" :note="__('content.layouts.preview_note')" />
    </div>
</div>
