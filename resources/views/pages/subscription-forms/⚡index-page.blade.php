<?php

use App\Enums\Permission;
use App\Models\SubscriptionForm;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    /**
     * The uuid of the form the delete confirmation is open for.
     */
    public ?string $formToDelete = null;

    public function mount(): void
    {
        Head::title(__('subscription_forms.meta.title'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, SubscriptionForm>
     */
    #[Computed]
    public function forms(): LengthAwarePaginator
    {
        $search = trim($this->search);

        return SubscriptionForm::query()
            ->with('mailingList')
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%'))
            ->latest()
            ->latest('id')
            ->paginate(25);
    }

    /**
     * Open the delete confirmation for the form.
     */
    public function confirmDelete(string $uuid): void
    {
        $this->authorize(Permission::FormsDelete->value);

        $this->formToDelete = SubscriptionForm::where('uuid', $uuid)->firstOrFail()->uuid;

        $this->dispatch('open-modal', name: 'delete-form');
    }

    public function deleteForm(): void
    {
        $this->authorize(Permission::FormsDelete->value);

        SubscriptionForm::where('uuid', $this->formToDelete)->firstOrFail()->delete();

        $this->formToDelete = null;
        unset($this->forms);

        // Deleting the only form of the last page would leave an empty page behind.
        if ($this->forms->isEmpty() && $this->getPage() > 1) {
            $this->previousPage();
        }

        Flux::toast(variant: 'success', text: __('subscription_forms.messages.deleted'));
    }

    /**
     * The name of the form the delete confirmation is open for.
     */
    #[Computed]
    public function formToDeleteName(): ?string
    {
        return $this->formToDelete ? SubscriptionForm::where('uuid', $this->formToDelete)->value('name') : null;
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscription_forms.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscription_forms.subheading') }}</p>
        </div>

        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
            @can(\App\Enums\Permission::FormsCreate->value)
                <x-button variant="primary" icon="plus" class="sm:order-last" :href="route('forms.create')" wire:navigate>
                    {{ __('subscription_forms.create') }}
                </x-button>
            @endcan

            <div class="w-full sm:w-72">
                <x-input
                    type="search"
                    name="search"
                    icon="magnifying-glass"
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('subscription_forms.search')"
                    :aria-label="__('subscription_forms.search')"
                />
            </div>
        </div>
    </div>

    <x-table :paginate="$this->forms" wire:loading.class="opacity-60" wire:target="search, gotoPage, nextPage, previousPage">
        <x-table.columns>
            <x-table.column>{{ __('subscription_forms.columns.name') }}</x-table.column>
            <x-table.column>{{ __('subscription_forms.columns.list') }}</x-table.column>
            <x-table.column>{{ __('subscription_forms.columns.type') }}</x-table.column>
            <x-table.column>{{ __('subscription_forms.columns.status') }}</x-table.column>
            <x-table.column align="end">{{ __('subscription_forms.columns.submissions') }}</x-table.column>
            <x-table.column>{{ __('subscription_forms.columns.created_at') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('subscription_forms.edit') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->forms as $form)
                <x-table.row :key="$form->id">
                    <x-table.cell variant="strong">
                        @can(\App\Enums\Permission::FormsUpdate->value)
                            <a href="{{ route('forms.edit', $form) }}" wire:navigate class="hover:text-accent-content hover:underline">{{ $form->name }}</a>
                        @else
                            {{ $form->name }}
                        @endcan
                    </x-table.cell>
                    <x-table.cell>{{ $form->mailingList->name }}</x-table.cell>
                    <x-table.cell>
                        <x-badge :color="$form->type->color()">{{ $form->type->label() }}</x-badge>
                    </x-table.cell>
                    <x-table.cell>
                        @if (! $form->is_active)
                            <x-badge>{{ __('subscription_forms.statuses.inactive') }}</x-badge>
                        @elseif ($form->mailingList->is_archived)
                            <x-badge color="amber">{{ __('subscription_forms.statuses.list_archived') }}</x-badge>
                        @else
                            <x-badge color="green">{{ __('subscription_forms.statuses.active') }}</x-badge>
                        @endif
                    </x-table.cell>
                    <x-table.cell align="end" class="tabular-nums">{{ number_format($form->submissions_count, 0, ',', ' ') }}</x-table.cell>
                    <x-table.cell>{{ $form->created_at?->translatedFormat('Y. m. d.') }}</x-table.cell>
                    <x-table.cell align="end">
                        <div class="flex items-center justify-end gap-1">
                            @if ($form->type === \App\Enums\SubscriptionFormType::Hosted)
                                <x-button size="sm" variant="ghost" icon="arrow-right" :href="route('subscription-forms.show', $form)" target="_blank" rel="noopener">
                                    {{ __('subscription_forms.open') }}
                                </x-button>
                            @endif

                            @can(\App\Enums\Permission::FormsUpdate->value)
                                <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('forms.edit', $form)" wire:navigate>
                                    {{ __('subscription_forms.edit') }}
                                </x-button>
                            @endcan

                            @can(\App\Enums\Permission::FormsDelete->value)
                                <x-button
                                    size="sm"
                                    variant="ghost"
                                    icon="trash"
                                    class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                    wire:click="confirmDelete('{{ $form->uuid }}')"
                                    :aria-label="__('subscription_forms.delete.button')"
                                    :title="__('subscription_forms.delete.button')"
                                />
                            @endcan
                        </div>
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="7">{{ __('subscription_forms.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @can(\App\Enums\Permission::FormsDelete->value)
        <x-modal.confirm
            name="delete-form"
            action="deleteForm"
            :heading="__('subscription_forms.delete.heading')"
            :confirm-label="__('subscription_forms.delete.confirm')"
        >
            {{ __('subscription_forms.delete.message', ['name' => $this->formToDeleteName]) }}
        </x-modal.confirm>
    @endcan
</div>
