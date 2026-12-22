<?php

use App\Enums\Permission;
use App\Models\CustomField;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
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
     * The uuid of the field the delete confirmation is open for.
     */
    public ?string $fieldToDelete = null;

    public function mount(): void
    {
        Head::title(__('custom_fields.meta.title'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * The field the delete confirmation is open for.
     */
    #[Computed]
    public function deleteCandidate(): ?CustomField
    {
        return $this->fieldToDelete ? CustomField::query()->where('uuid', $this->fieldToDelete)->first() : null;
    }

    public function confirmDelete(string $uuid): void
    {
        $this->authorize(Permission::FieldsDelete->value);

        $this->fieldToDelete = CustomField::query()->where('uuid', $uuid)->firstOrFail()->uuid;
        unset($this->deleteCandidate);

        $this->dispatch('open-modal', name: 'delete-custom-field');
    }

    public function delete(): void
    {
        $this->authorize(Permission::FieldsDelete->value);

        $field = CustomField::query()->where('uuid', $this->fieldToDelete)->firstOrFail();
        $this->fieldToDelete = null;

        $field->delete();
        unset($this->fields);

        Flux::toast(variant: 'success', text: __('custom_fields.delete.deleted', ['label' => $field->label]));
    }

    /**
     * @return LengthAwarePaginator<int, CustomField>
     */
    #[Computed]
    public function fields(): LengthAwarePaginator
    {
        $search = trim($this->search);

        return CustomField::query()
            ->when($search !== '', fn ($query) => $query->where(
                fn ($query) => $query->where('label', 'like', '%'.$search.'%')->orWhere('key', 'like', '%'.$search.'%'),
            ))
            ->orderBy('label')
            ->paginate(15)
            ->through(function (CustomField $field): CustomField {
                $field->setAttribute('filled_count', $field->subscribersFilledCount());

                return $field;
            });
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('custom_fields.heading') }}</h1>
            <p class="mt-1 max-w-2xl text-sm text-neutral-500 dark:text-neutral-400">{{ __('custom_fields.subheading') }}</p>
        </div>

        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
            @can(\App\Enums\Permission::FieldsCreate->value)
                <x-button variant="primary" icon="plus" class="sm:order-last" :href="route('fields.create')" wire:navigate>
                    {{ __('custom_fields.create') }}
                </x-button>
            @endcan

            <div class="w-full sm:w-72">
                <x-input
                    type="search"
                    name="search"
                    icon="magnifying-glass"
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('custom_fields.search')"
                    :aria-label="__('custom_fields.search')"
                />
            </div>
        </div>
    </div>

    <x-table :paginate="$this->fields" wire:loading.class="opacity-60" wire:target="search, gotoPage, nextPage, previousPage">
        <x-table.columns>
            <x-table.column>{{ __('custom_fields.columns.label') }}</x-table.column>
            <x-table.column>{{ __('custom_fields.columns.key') }}</x-table.column>
            <x-table.column>{{ __('custom_fields.columns.type') }}</x-table.column>
            <x-table.column>{{ __('custom_fields.columns.subscribers') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('custom_fields.columns.actions') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->fields as $field)
                <x-table.row :key="$field->id">
                    <x-table.cell variant="strong">{{ $field->label }}</x-table.cell>
                    <x-table.cell><code class="font-mono text-xs">{{ \App\Mail\MergeTags::tag($field->key) }}</code></x-table.cell>
                    <x-table.cell>{{ $field->type->label() }}</x-table.cell>
                    <x-table.cell>{{ number_format($field->filled_count, 0, ',', ' ') }}</x-table.cell>
                    <x-table.cell align="end">
                        @can(\App\Enums\Permission::FieldsUpdate->value)
                            <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('fields.edit', $field)" wire:navigate>
                                {{ __('custom_fields.actions.edit') }}
                            </x-button>
                        @endcan

                        @can(\App\Enums\Permission::FieldsDelete->value)
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="confirmDelete('{{ $field->uuid }}')"
                                :aria-label="__('custom_fields.actions.delete')"
                                :title="__('custom_fields.actions.delete')"
                                data-test="delete-custom-field"
                            />
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="5">{{ __('custom_fields.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @can(\App\Enums\Permission::FieldsDelete->value)
        <x-modal.confirm
            name="delete-custom-field"
            action="delete"
            :heading="__('custom_fields.delete.heading')"
            :confirm-label="__('custom_fields.delete.confirm')"
        >
            @if ($candidate = $this->deleteCandidate)
                {{ __('custom_fields.delete.message', ['label' => $candidate->label]) }}
            @endif
        </x-modal.confirm>
    @endcan
</div>
