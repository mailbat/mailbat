<?php

use App\Enums\DelayUnit;
use App\Models\Campaign;
use App\Models\CampaignEmail;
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

    /**
     * The columns the table may be sorted by.
     *
     * @var list<string>
     */
    private const array SORTABLE_COLUMNS = ['name', 'emails_count', 'created_at'];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'created_at')]
    public string $sortBy = 'created_at';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    public function mount(): void
    {
        Head::title(__('campaigns.meta.title'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * Sort by the given column, or flip the direction when it is already the sorted one.
     */
    public function sort(string $column): void
    {
        if (! in_array($column, self::SORTABLE_COLUMNS, true)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = $column === 'name' ? 'asc' : 'desc';
        }

        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, Campaign>
     */
    #[Computed]
    public function campaigns(): LengthAwarePaginator
    {
        // URL parameters can be tampered with, so only whitelisted values reach the query.
        $sortBy = in_array($this->sortBy, self::SORTABLE_COLUMNS, true) ? $this->sortBy : 'created_at';
        $sortDirection = $this->sortDirection === 'asc' ? 'asc' : 'desc';
        $search = trim($this->search);

        return Campaign::query()
            ->withCount('emails')
            ->with(['mailingLists' => fn ($query) => $query->orderBy('name'), 'emails'])
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderBy($sortBy, $sortDirection)
            ->orderBy('id')
            ->paginate(25);
    }

    /**
     * The time from the start of the campaign until its last email, in words.
     */
    public function durationOf(Campaign $campaign): string
    {
        return DelayUnit::describeMinutes($campaign->emails->sum(fn (CampaignEmail $email): int => $email->delayInMinutes()));
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('campaigns.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.subheading') }}</p>
        </div>

        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
            @can(\App\Enums\Permission::CampaignsCreate->value)
                <x-button variant="primary" icon="plus" class="sm:order-last" :href="route('campaigns.create')" wire:navigate>
                    {{ __('campaigns.create') }}
                </x-button>
            @endcan

            <div class="w-full sm:w-72">
                <x-input
                    type="search"
                    name="search"
                    icon="magnifying-glass"
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('campaigns.search')"
                    :aria-label="__('campaigns.search')"
                />
            </div>
        </div>
    </div>

    <x-table :paginate="$this->campaigns" wire:loading.class="opacity-60" wire:target="search, sort, gotoPage, nextPage, previousPage">
        <x-table.columns>
            <x-table.column sortable :sorted="$sortBy === 'name'" :direction="$sortDirection" wire:click="sort('name')">
                {{ __('campaigns.columns.name') }}
            </x-table.column>
            <x-table.column>{{ __('campaigns.columns.lists') }}</x-table.column>
            <x-table.column sortable :sorted="$sortBy === 'emails_count'" :direction="$sortDirection" wire:click="sort('emails_count')">
                {{ __('campaigns.columns.emails') }}
            </x-table.column>
            <x-table.column>{{ __('campaigns.columns.duration') }}</x-table.column>
            <x-table.column sortable :sorted="$sortBy === 'created_at'" :direction="$sortDirection" wire:click="sort('created_at')">
                {{ __('campaigns.columns.created_at') }}
            </x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('campaigns.edit') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->campaigns as $campaign)
                <x-table.row :key="$campaign->id">
                    <x-table.cell variant="strong">
                        <a href="{{ route('campaigns.show', $campaign) }}" wire:navigate class="hover:text-accent-content hover:underline">{{ $campaign->name }}</a>
                    </x-table.cell>
                    <x-table.cell class="whitespace-normal!">
                        <div class="flex max-w-xs flex-wrap gap-1">
                            @forelse ($campaign->mailingLists as $mailingList)
                                <x-badge>{{ $mailingList->name }}</x-badge>
                            @empty
                                <span class="text-neutral-400 dark:text-neutral-500">{{ __('campaigns.no_lists') }}</span>
                            @endforelse
                        </div>
                    </x-table.cell>
                    <x-table.cell>{{ __('campaigns.emails_count', ['count' => $campaign->emails_count]) }}</x-table.cell>
                    <x-table.cell>{{ $campaign->emails_count > 0 ? $this->durationOf($campaign) : '–' }}</x-table.cell>
                    <x-table.cell>{{ $campaign->created_at?->translatedFormat('Y. m. d.') }}</x-table.cell>
                    <x-table.cell align="end">
                        <div class="flex items-center justify-end gap-1">
                            <x-button size="sm" variant="ghost" icon="queue-list" :href="route('campaigns.show', $campaign)" wire:navigate>
                                {{ __('campaigns.sequence') }}
                            </x-button>

                            @can(\App\Enums\Permission::CampaignsUpdate->value)
                                <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('campaigns.edit', $campaign)" wire:navigate>
                                    {{ __('campaigns.edit') }}
                                </x-button>
                            @endcan
                        </div>
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="6">{{ __('campaigns.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>
</div>
