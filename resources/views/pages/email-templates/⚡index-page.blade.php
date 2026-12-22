<?php

use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Livewire\Toast;
use App\Mail\CampaignMail;
use App\Mail\StarterTemplates;
use App\Models\EmailTemplate;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $search = '';

    /**
     * The name of the new template the dialog creates.
     */
    public string $newTemplateName = '';

    public string $newTemplateFormat = EmailFormat::Blocks->value;

    /**
     * The id of the template the delete dialog is open for.
     */
    public ?int $templateToDelete = null;

    public function mount(): void
    {
        Head::title(__('content.templates.meta.title'));
    }

    #[Computed]
    public function canManage(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsUpdate->value);
    }

    /**
     * @return LengthAwarePaginator<int, EmailTemplate>
     */
    #[Computed]
    public function templates(): LengthAwarePaginator
    {
        return EmailTemplate::query()
            ->with('layout')
            ->search($this->search)
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(12);
    }

    /**
     * The templates the library offers out of the box.
     *
     * @return array<string, EmailTemplate>
     */
    #[Computed]
    public function starterTemplates(): array
    {
        return StarterTemplates::all();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * The template as the emails made from it look, for its picture in the list.
     */
    public function thumbnail(EmailTemplate $template): string
    {
        return CampaignMail::previewDocument($template->toEmail());
    }

    public function openCreateDialog(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->reset('newTemplateName', 'newTemplateFormat');
        $this->resetValidation();

        $this->dispatch('open-modal', name: 'new-template');
    }

    /**
     * Create an empty template and open it in the editor.
     */
    public function createTemplate(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->newTemplateName = trim($this->newTemplateName);

        $this->validate([
            'newTemplateName' => ['required', 'string', 'max:255'],
            'newTemplateFormat' => ['required', Rule::enum(EmailFormat::class)],
        ], attributes: [
            'newTemplateName' => __('content.templates.name'),
            'newTemplateFormat' => __('campaigns.email.format'),
        ]);

        $template = EmailTemplate::query()->create([
            'user_id' => auth()->id(),
            'name' => $this->newTemplateName,
            'format' => $this->newTemplateFormat,
        ]);

        Toast::success(__('content.templates.messages.created'));

        $this->redirectRoute('email-templates.edit', $template, navigate: true);
    }

    /**
     * Copy a starter template into the library and open the copy in the editor.
     */
    public function useStarterTemplate(string $key): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $template = StarterTemplates::find($key);

        if (is_null($template)) {
            return;
        }

        $template->user_id = auth()->id();
        $template->save();

        Toast::success(__('content.templates.messages.created'));

        $this->redirectRoute('email-templates.edit', $template, navigate: true);
    }

    public function duplicateTemplate(int $templateId): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        EmailTemplate::query()->findOrFail($templateId)->duplicate();

        unset($this->templates);
        Toast::success(__('content.templates.messages.duplicated'));
    }

    public function confirmDelete(int $templateId): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->templateToDelete = $templateId;

        $this->dispatch('open-modal', name: 'delete-template');
    }

    /**
     * The name of the template the delete dialog is open for.
     */
    #[Computed]
    public function templateToDeleteName(): ?string
    {
        return is_null($this->templateToDelete) ? null : EmailTemplate::query()->whereKey($this->templateToDelete)->value('name');
    }

    /**
     * Delete the template. The emails made from it keep their content: they got a copy.
     */
    public function deleteTemplate(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        EmailTemplate::query()->whereKey($this->templateToDelete)->delete();

        $this->templateToDelete = null;
        unset($this->templates);

        $this->dispatch('close-modal', name: 'delete-template');
        Toast::success(__('content.templates.messages.deleted'));
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('content.templates.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.templates.subheading') }}</p>
        </div>

        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
            @if ($this->canManage)
                <x-button variant="primary" icon="plus" class="whitespace-nowrap sm:order-last" wire:click="openCreateDialog" data-test="new-template">
                    {{ __('content.templates.new') }}
                </x-button>
            @endif

            <div class="w-full sm:w-72">
                <x-input type="search" name="search" icon="magnifying-glass" wire:model.live.debounce.300ms="search" :placeholder="__('content.templates.search')" :aria-label="__('content.templates.search')" />
            </div>
        </div>
    </div>

    {{-- Own templates --}}
    @if ($this->templates->isEmpty())
        <x-card>
            <div class="flex flex-col items-center gap-2 py-8 text-center">
                <x-icon.document-text class="size-8 text-neutral-300 dark:text-neutral-600" />
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $search === '' ? __('content.templates.empty') : __('content.templates.no_results') }}</p>
            </div>
        </x-card>
    @else
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" data-test="template-list">
            @foreach ($this->templates as $template)
                <x-card wire:key="template-{{ $template->id }}" flush class="flex flex-col">
                    <x-email-editor.thumbnail :document="$this->thumbnail($template)" />
                    <div class="flex flex-1 flex-col gap-1 border-t border-neutral-200 p-4 dark:border-neutral-800">
                        <div class="flex items-start justify-between gap-2">
                            <a href="{{ route('email-templates.edit', $template) }}" wire:navigate class="font-medium text-neutral-900 hover:text-accent-content hover:underline dark:text-neutral-100">{{ $template->name }}</a>
                            <x-badge class="shrink-0">{{ $template->format->label() }}</x-badge>
                        </div>
                        @if (filled($template->description))
                            <p class="line-clamp-2 text-sm text-neutral-500 dark:text-neutral-400">{{ $template->description }}</p>
                        @endif
                        <p class="mt-auto pt-2 text-xs text-neutral-500 dark:text-neutral-400">
                            {{ $template->layout ? __('content.templates.in_layout', ['name' => $template->layout->name]) : __('content.templates.default_layout') }}
                        </p>
                    </div>
                    <div class="flex items-center justify-end gap-1 border-t border-neutral-200 px-3 py-2 dark:border-neutral-800">
                        <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('email-templates.edit', $template)" wire:navigate>{{ $this->canManage ? __('content.edit') : __('content.view') }}</x-button>
                        @if ($this->canManage)
                            <x-button size="sm" variant="ghost" icon="document-duplicate" wire:click="duplicateTemplate({{ $template->id }})" :aria-label="__('content.duplicate')" :title="__('content.duplicate')" data-test="duplicate-template" />
                            <x-button size="sm" variant="ghost" icon="trash" class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!" wire:click="confirmDelete({{ $template->id }})" :aria-label="__('content.delete')" :title="__('content.delete')" data-test="delete-template" />
                        @endif
                    </div>
                </x-card>
            @endforeach
        </div>

        {{ $this->templates->links() }}
    @endif

    {{-- Starter templates --}}
    <div class="flex flex-col gap-4">
        <div>
            <h2 class="text-base font-semibold text-neutral-900 dark:text-neutral-100">{{ __('content.templates.starters') }}</h2>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.templates.starters_description') }}</p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" data-test="starter-templates">
            @foreach ($this->starterTemplates as $key => $starter)
                <x-card wire:key="starter-{{ $key }}" flush class="flex flex-col">
                    <x-email-editor.thumbnail :document="$this->thumbnail($starter)" />
                    <div class="flex flex-1 flex-col gap-1 border-t border-neutral-200 p-4 dark:border-neutral-800">
                        <p class="font-medium text-neutral-900 dark:text-neutral-100">{{ $starter->name }}</p>
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $starter->description }}</p>
                    </div>
                    @if ($this->canManage)
                        <div class="flex justify-end border-t border-neutral-200 px-3 py-2 dark:border-neutral-800">
                            <x-button size="sm" variant="ghost" icon="plus" wire:click="useStarterTemplate('{{ $key }}')" data-test="use-starter">{{ __('content.templates.use_starter') }}</x-button>
                        </div>
                    @endif
                </x-card>
            @endforeach
        </div>
    </div>

    @if ($this->canManage)
        <x-modal name="new-template" :heading="__('content.templates.new_heading')">
            <form id="new-template-form" wire:submit="createTemplate" class="flex flex-col gap-5 pt-2">
                <div class="space-y-2">
                    <x-input id="new-template-name" name="newTemplateName" wire:model="newTemplateName" :label="__('content.templates.name')" required />
                    @error('newTemplateName')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
                <div class="space-y-2">
                    <x-select id="new-template-format" name="newTemplateFormat" wire:model="newTemplateFormat" :label="__('campaigns.email.format')" :options="\App\Enums\EmailFormat::options()" />
                    @error('newTemplateFormat')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </form>

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                <x-button type="submit" form="new-template-form" variant="primary" wire:loading.attr="disabled" wire:target="createTemplate">{{ __('content.templates.create') }}</x-button>
            </x-slot:footer>
        </x-modal>

        <x-modal name="delete-template" :heading="__('content.templates.delete_heading')">
            <p class="pt-2 text-sm text-neutral-600 dark:text-neutral-400">{{ __('content.templates.delete_message', ['name' => $this->templateToDeleteName]) }}</p>

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                <x-button variant="danger" wire:click="deleteTemplate" data-test="confirm-delete-template">{{ __('content.delete') }}</x-button>
            </x-slot:footer>
        </x-modal>
    @endif
</div>
