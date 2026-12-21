<?php

use App\Enums\Permission;
use App\Models\Segment;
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
     * The uuid of the segment the delete confirmation is open for.
     */
    public ?string $segmentToDelete = null;

    public function mount(): void
    {
        Head::title(__('segments.meta.title'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * The segment the delete confirmation is open for.
     */
    #[Computed]
    public function deleteCandidate(): ?Segment
    {
        return $this->segmentToDelete ? Segment::query()->where('uuid', $this->segmentToDelete)->first() : null;
    }

    /**
     * Open the delete confirmation, unless a campaign still uses the segment.
     */
    public function confirmDelete(string $uuid): void
    {
        $this->authorize(Permission::SegmentsDelete->value);

        $segment = Segment::query()->where('uuid', $uuid)->firstOrFail();

        if (! $segment->canBeDeleted()) {
            Flux::toast(variant: 'danger', text: __('segments.delete.in_use'));

            return;
        }

        $this->segmentToDelete = $segment->uuid;
        unset($this->deleteCandidate);

        $this->dispatch('open-modal', name: 'delete-segment');
    }

    public function delete(): void
    {
        $this->authorize(Permission::SegmentsDelete->value);

        $segment = Segment::query()->where('uuid', $this->segmentToDelete)->firstOrFail();
        $this->segmentToDelete = null;

        // Checked again: a campaign may have been limited to the segment since the confirmation opened.
        if (! $segment->canBeDeleted()) {
            Flux::toast(variant: 'danger', text: __('segments.delete.in_use'));

            return;
        }

        $segment->delete();
        unset($this->segments);

        Flux::toast(variant: 'success', text: __('segments.delete.deleted', ['name' => $segment->name]));
    }

    /**
     * @return LengthAwarePaginator<int, Segment>
     */
    #[Computed]
    public function segments(): LengthAwarePaginator
    {
        return Segment::query()
            ->withCount('campaigns')
            ->when(trim($this->search) !== '', fn ($query) => $query->where('name', 'like', '%'.trim($this->search).'%'))
            ->orderBy('name')
            ->paginate(15)
            ->through(function (Segment $segment): Segment {
                $segment->setAttribute('subscribers_count', $segment->subscribers()->count());

                return $segment;
            });
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('segments.heading') }}</h1>
            <p class="mt-1 max-w-2xl text-sm text-neutral-500 dark:text-neutral-400">{{ __('segments.subheading') }}</p>
        </div>

        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
            @can(\App\Enums\Permission::SegmentsCreate->value)
                <x-button variant="primary" icon="plus" class="sm:order-last" :href="route('segments.create')" wire:navigate>
                    {{ __('segments.create') }}
                </x-button>
            @endcan

            <div class="w-full sm:w-72">
                <x-input
                    type="search"
                    name="search"
                    icon="magnifying-glass"
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('segments.search')"
                    :aria-label="__('segments.search')"
                />
            </div>
        </div>
    </div>

    <x-table :paginate="$this->segments" wire:loading.class="opacity-60" wire:target="search, gotoPage, nextPage, previousPage">
        <x-table.columns>
            <x-table.column>{{ __('segments.columns.name') }}</x-table.column>
            <x-table.column>{{ __('segments.columns.conditions') }}</x-table.column>
            <x-table.column>{{ __('segments.columns.subscribers') }}</x-table.column>
            <x-table.column>{{ __('segments.columns.campaigns') }}</x-table.column>
            <x-table.column>{{ __('segments.columns.updated_at') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('segments.columns.actions') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->segments as $segment)
                <x-table.row :key="$segment->id">
                    <x-table.cell variant="strong">{{ $segment->name }}</x-table.cell>
                    <x-table.cell>
                        {{ trans_choice('segments.conditions_summary', count($segment->conditions), ['count' => count($segment->conditions), 'match' => $segment->match->label()]) }}
                    </x-table.cell>
                    <x-table.cell>{{ number_format($segment->subscribers_count, 0, ',', ' ') }}</x-table.cell>
                    <x-table.cell>{{ $segment->campaigns_count }}</x-table.cell>
                    <x-table.cell>{{ $segment->updated_at?->translatedFormat('Y. m. d.') }}</x-table.cell>
                    <x-table.cell align="end">
                        @can(\App\Enums\Permission::SegmentsUpdate->value)
                            <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('segments.edit', $segment)" wire:navigate>
                                {{ __('segments.actions.edit') }}
                            </x-button>
                        @endcan

                        @can(\App\Enums\Permission::SegmentsDelete->value)
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="confirmDelete('{{ $segment->uuid }}')"
                                :aria-label="__('segments.actions.delete')"
                                :title="__('segments.actions.delete')"
                                data-test="delete-segment"
                            />
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="6">{{ __('segments.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @can(\App\Enums\Permission::SegmentsDelete->value)
        <x-modal.confirm
            name="delete-segment"
            action="delete"
            :heading="__('segments.delete.heading')"
            :confirm-label="__('segments.delete.confirm')"
        >
            @if ($candidate = $this->deleteCandidate)
                {{ __('segments.delete.message', ['name' => $candidate->name]) }}
            @endif
        </x-modal.confirm>
    @endcan
</div>
