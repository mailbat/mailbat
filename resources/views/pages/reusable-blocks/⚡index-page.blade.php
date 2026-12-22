<?php

use App\Enums\EmailBlockType;
use App\Enums\Permission;
use App\Livewire\Toast;
use App\Mail\CampaignMail;
use App\Models\ReusableBlock;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $search = '';

    /**
     * The name of the new reusable block the dialog creates.
     */
    public string $newBlockName = '';

    /**
     * The id of the reusable block the delete dialog is open for.
     */
    public ?int $blockToDelete = null;

    public function mount(): void
    {
        Head::title(__('content.blocks.meta.title'));
    }

    #[Computed]
    public function canManage(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsUpdate->value);
    }

    /**
     * @return LengthAwarePaginator<int, ReusableBlock>
     */
    #[Computed]
    public function reusableBlocks(): LengthAwarePaginator
    {
        return ReusableBlock::query()->search($this->search)->orderBy('name')->orderBy('id')->paginate(12);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * The blocks as they look in an email, for their picture in the list.
     */
    public function thumbnail(ReusableBlock $reusableBlock): string
    {
        return CampaignMail::previewDocument($reusableBlock->toEmail());
    }

    public function openCreateDialog(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->reset('newBlockName');
        $this->resetValidation();

        $this->dispatch('open-modal', name: 'new-reusable-block');
    }

    /**
     * Create a reusable block with a text block to start from, and open it in the editor.
     */
    public function createBlock(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->newBlockName = trim($this->newBlockName);

        $this->validate(
            ['newBlockName' => ['required', 'string', 'max:255']],
            attributes: ['newBlockName' => __('content.blocks.name')],
        );

        $reusableBlock = ReusableBlock::query()->create([
            'user_id' => auth()->id(),
            'name' => $this->newBlockName,
            'blocks' => [['id' => ReusableBlock::newBlockId(), 'type' => EmailBlockType::Text->value, ...EmailBlockType::Text->defaults()]],
        ]);

        Toast::success(__('content.blocks.messages.created'));

        $this->redirectRoute('reusable-blocks.edit', $reusableBlock, navigate: true);
    }

    public function confirmDelete(int $blockId): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->blockToDelete = $blockId;

        $this->dispatch('open-modal', name: 'delete-reusable-block');
    }

    #[Computed]
    public function blockToDeleteName(): ?string
    {
        return is_null($this->blockToDelete) ? null : ReusableBlock::query()->whereKey($this->blockToDelete)->value('name');
    }

    /**
     * Delete the reusable block. The emails it was put into keep their copy of it.
     */
    public function deleteBlock(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        ReusableBlock::query()->whereKey($this->blockToDelete)->delete();

        $this->blockToDelete = null;
        unset($this->reusableBlocks);

        $this->dispatch('close-modal', name: 'delete-reusable-block');
        Toast::success(__('content.blocks.messages.deleted'));
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('content.blocks.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.blocks.subheading') }}</p>
        </div>

        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
            @if ($this->canManage)
                <x-button variant="primary" icon="plus" class="whitespace-nowrap sm:order-last" wire:click="openCreateDialog" data-test="new-reusable-block">
                    {{ __('content.blocks.new') }}
                </x-button>
            @endif

            <div class="w-full sm:w-72">
                <x-input type="search" name="search" icon="magnifying-glass" wire:model.live.debounce.300ms="search" :placeholder="__('content.blocks.search')" :aria-label="__('content.blocks.search')" />
            </div>
        </div>
    </div>

    @if ($this->reusableBlocks->isEmpty())
        <x-card>
            <div class="flex flex-col items-center gap-2 py-8 text-center">
                <x-icon.squares-plus class="size-8 text-neutral-300 dark:text-neutral-600" />
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $search === '' ? __('content.blocks.empty') : __('content.blocks.no_results') }}</p>
            </div>
        </x-card>
    @else
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" data-test="reusable-block-list">
            @foreach ($this->reusableBlocks as $reusableBlock)
                <x-card wire:key="reusable-block-{{ $reusableBlock->id }}" flush class="flex flex-col">
                    <x-email-editor.thumbnail :document="$this->thumbnail($reusableBlock)" />
                    <div class="flex flex-1 flex-col gap-1 border-t border-neutral-200 p-4 dark:border-neutral-800">
                        <a href="{{ route('reusable-blocks.edit', $reusableBlock) }}" wire:navigate class="font-medium text-neutral-900 hover:text-accent-content hover:underline dark:text-neutral-100">{{ $reusableBlock->name }}</a>
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ trans_choice('content.blocks.block_count', count($reusableBlock->blocks), ['count' => count($reusableBlock->blocks)]) }}</p>
                    </div>
                    <div class="flex items-center justify-end gap-1 border-t border-neutral-200 px-3 py-2 dark:border-neutral-800">
                        <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('reusable-blocks.edit', $reusableBlock)" wire:navigate>{{ $this->canManage ? __('content.edit') : __('content.view') }}</x-button>
                        @if ($this->canManage)
                            <x-button size="sm" variant="ghost" icon="trash" class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!" wire:click="confirmDelete({{ $reusableBlock->id }})" :aria-label="__('content.delete')" :title="__('content.delete')" data-test="delete-reusable-block" />
                        @endif
                    </div>
                </x-card>
            @endforeach
        </div>

        {{ $this->reusableBlocks->links() }}
    @endif

    @if ($this->canManage)
        <x-modal name="new-reusable-block" :heading="__('content.blocks.new_heading')">
            <form id="new-reusable-block-form" wire:submit="createBlock" class="flex flex-col gap-4 pt-2">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('content.blocks.new_description') }}</p>
                <div class="space-y-2">
                    <x-input id="new-block-name" name="newBlockName" wire:model="newBlockName" :label="__('content.blocks.name')" :placeholder="__('content.blocks.name_placeholder')" required />
                    @error('newBlockName')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </form>

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                <x-button type="submit" form="new-reusable-block-form" variant="primary" wire:loading.attr="disabled" wire:target="createBlock">{{ __('content.blocks.create') }}</x-button>
            </x-slot:footer>
        </x-modal>

        <x-modal name="delete-reusable-block" :heading="__('content.blocks.delete_heading')">
            <p class="pt-2 text-sm text-neutral-600 dark:text-neutral-400">{{ __('content.blocks.delete_message', ['name' => $this->blockToDeleteName]) }}</p>

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                <x-button variant="danger" wire:click="deleteBlock" data-test="confirm-delete-reusable-block">{{ __('content.delete') }}</x-button>
            </x-slot:footer>
        </x-modal>
    @endif
</div>
