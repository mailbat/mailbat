<?php

use App\Enums\Permission;
use App\Livewire\Toast;
use App\Models\EmailLayout;
use Illuminate\Database\Eloquent\Collection;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The id of the layout the delete dialog is open for.
     */
    public ?int $layoutToDelete = null;

    public function mount(): void
    {
        Head::title(__('content.layouts.meta.title'));
    }

    #[Computed]
    public function canManage(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsUpdate->value);
    }

    /**
     * Every layout, the default first, with the number of emails and templates that chose it.
     *
     * @return Collection<int, EmailLayout>
     */
    #[Computed]
    public function layouts(): Collection
    {
        return EmailLayout::query()
            ->withCount(['campaignEmails', 'emailTemplates'])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function makeDefault(int $layoutId): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        EmailLayout::query()->findOrFail($layoutId)->makeDefault();

        unset($this->layouts);
        Toast::success(__('content.layouts.messages.made_default'));
    }

    /**
     * Go back to the built-in mail theme for the emails that choose no layout.
     */
    public function clearDefault(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        EmailLayout::query()->where('is_default', true)->update(['is_default' => false]);

        unset($this->layouts);
        Toast::success(__('content.layouts.messages.default_cleared'));
    }

    public function confirmDelete(int $layoutId): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->layoutToDelete = $layoutId;

        $this->dispatch('open-modal', name: 'delete-layout');
    }

    #[Computed]
    public function layoutToDeleteRecord(): ?EmailLayout
    {
        return is_null($this->layoutToDelete) ? null : $this->layouts->firstWhere('id', $this->layoutToDelete);
    }

    /**
     * Delete the layout. The emails and templates that chose it get the default layout from then on.
     */
    public function deleteLayout(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        EmailLayout::query()->whereKey($this->layoutToDelete)->delete();

        $this->layoutToDelete = null;
        unset($this->layouts, $this->layoutToDeleteRecord);

        $this->dispatch('close-modal', name: 'delete-layout');
        Toast::success(__('content.layouts.messages.deleted'));
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('content.layouts.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.layouts.subheading') }}</p>
        </div>

        @if ($this->canManage)
            <x-button variant="primary" icon="plus" :href="route('email-layouts.create')" wire:navigate data-test="new-layout">{{ __('content.layouts.new') }}</x-button>
        @endif
    </div>

    <x-card flush>
        <ul class="divide-y divide-neutral-200 dark:divide-neutral-800" data-test="layout-list">
            {{-- The built-in mail theme: what the emails get when there is no default layout --}}
            <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
                <div class="min-w-0">
                    <div class="flex items-center gap-2">
                        <p class="font-medium text-neutral-900 dark:text-neutral-100">{{ __('content.layouts.theme') }}</p>
                        @if ($this->layouts->doesntContain('is_default', true))
                            <x-badge color="accent" data-test="default-layout">{{ __('content.layouts.default') }}</x-badge>
                        @endif
                    </div>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.layouts.theme_description') }}</p>
                </div>
                @if ($this->canManage && $this->layouts->contains('is_default', true))
                    <x-button size="sm" variant="ghost" wire:click="clearDefault" data-test="use-theme">{{ __('content.layouts.make_default') }}</x-button>
                @endif
            </li>

            @foreach ($this->layouts as $layout)
                <li wire:key="layout-{{ $layout->id }}" class="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <a href="{{ route('email-layouts.edit', $layout) }}" wire:navigate class="font-medium text-neutral-900 hover:text-accent-content hover:underline dark:text-neutral-100">{{ $layout->name }}</a>
                            @if ($layout->is_default)
                                <x-badge color="accent" data-test="default-layout">{{ __('content.layouts.default') }}</x-badge>
                            @endif
                        </div>
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">
                            {{ __('content.layouts.usage', ['emails' => $layout->campaign_emails_count, 'templates' => $layout->email_templates_count]) }}
                        </p>
                    </div>
                    <div class="flex items-center gap-1">
                        @if ($this->canManage && ! $layout->is_default)
                            <x-button size="sm" variant="ghost" wire:click="makeDefault({{ $layout->id }})" data-test="make-default">{{ __('content.layouts.make_default') }}</x-button>
                        @endif
                        <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('email-layouts.edit', $layout)" wire:navigate>{{ $this->canManage ? __('content.edit') : __('content.view') }}</x-button>
                        @if ($this->canManage)
                            <x-button size="sm" variant="ghost" icon="trash" class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!" wire:click="confirmDelete({{ $layout->id }})" :aria-label="__('content.delete')" :title="__('content.delete')" data-test="delete-layout" />
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    </x-card>

    @if ($this->canManage)
        <x-modal name="delete-layout" :heading="__('content.layouts.delete_heading')">
            @if ($layout = $this->layoutToDeleteRecord)
                <p class="pt-2 text-sm text-neutral-600 dark:text-neutral-400">{{ __('content.layouts.delete_message', ['name' => $layout->name]) }}</p>
                @if ($layout->campaign_emails_count + $layout->email_templates_count > 0)
                    <p class="mt-3 text-sm text-amber-700 dark:text-amber-400">{{ __('content.layouts.delete_in_use', ['emails' => $layout->campaign_emails_count, 'templates' => $layout->email_templates_count]) }}</p>
                @endif
            @endif

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                <x-button variant="danger" wire:click="deleteLayout" data-test="confirm-delete-layout">{{ __('content.delete') }}</x-button>
            </x-slot:footer>
        </x-modal>
    @endif
</div>
