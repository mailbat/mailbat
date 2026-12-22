<?php

use App\Enums\Permission;
use App\Models\MailingList;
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

    /**
     * The columns the table may be sorted by.
     *
     * @var list<string>
     */
    private const array SORTABLE_COLUMNS = ['name', 'subscribers_count', 'created_at'];

    #[Url(except: '')]
    public string $search = '';

    /**
     * Whether the archived lists are listed instead of the active ones.
     */
    #[Url(as: 'archived', except: false)]
    public bool $showArchived = false;

    #[Url(except: 'name')]
    public string $sortBy = 'name';

    #[Url(except: 'asc')]
    public string $sortDirection = 'asc';

    /**
     * The uuid of the list the delete confirmation is open for.
     */
    public ?string $listToDelete = null;

    public function mount(): void
    {
        Head::title(__('mailing_lists.meta.title'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function showArchivedLists(bool $showArchived): void
    {
        $this->showArchived = $showArchived;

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
     * The list the delete confirmation is open for, with the number of its subscription forms.
     */
    #[Computed]
    public function deleteCandidate(): ?MailingList
    {
        return $this->listToDelete
            ? MailingList::query()->withCount(['subscribers', 'subscriptionForms'])->where('uuid', $this->listToDelete)->first()
            : null;
    }

    /**
     * Open the delete confirmation, unless a campaign or a running import still uses the list.
     */
    public function confirmDelete(string $uuid): void
    {
        $this->authorize(Permission::ListsDelete->value);

        $mailingList = MailingList::query()->where('uuid', $uuid)->firstOrFail();

        if (! $mailingList->canBeDeleted()) {
            Flux::toast(variant: 'danger', text: __('mailing_lists.delete.in_use'));

            return;
        }

        $this->listToDelete = $mailingList->uuid;
        unset($this->deleteCandidate);

        $this->dispatch('open-modal', name: 'delete-list');
    }

    /**
     * Delete the list with its memberships and subscription forms. The subscribers stay.
     */
    public function delete(): void
    {
        $this->authorize(Permission::ListsDelete->value);

        $mailingList = MailingList::query()->where('uuid', $this->listToDelete)->firstOrFail();
        $this->listToDelete = null;

        // Checked again: a campaign may have been sent to the list since the confirmation opened.
        if (! $mailingList->canBeDeleted()) {
            Flux::toast(variant: 'danger', text: __('mailing_lists.delete.in_use'));

            return;
        }

        $mailingList->delete();
        unset($this->mailingLists, $this->listCounts, $this->deleteCandidate);

        // Deleting the only list of the last page would leave an empty page behind.
        if ($this->mailingLists->isEmpty() && $this->getPage() > 1) {
            $this->previousPage();
        }

        Flux::toast(variant: 'success', text: __('mailing_lists.delete.deleted', ['name' => $mailingList->name]));
    }

    /**
     * The number of active and archived lists.
     *
     * @return array{active: int, archived: int}
     */
    #[Computed]
    public function listCounts(): array
    {
        $archivedCount = MailingList::query()->where('is_archived', true)->count();

        return [
            'active' => MailingList::query()->count() - $archivedCount,
            'archived' => $archivedCount,
        ];
    }

    /**
     * @return LengthAwarePaginator<int, MailingList>
     */
    #[Computed]
    public function mailingLists(): LengthAwarePaginator
    {
        // URL parameters can be tampered with, so only whitelisted values reach the query.
        $sortBy = in_array($this->sortBy, self::SORTABLE_COLUMNS, true) ? $this->sortBy : 'name';
        $sortDirection = $this->sortDirection === 'desc' ? 'desc' : 'asc';
        $search = trim($this->search);

        return MailingList::query()
            ->withCount('subscribers')
            ->where('is_archived', $this->showArchived)
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderBy($sortBy, $sortDirection)
            ->orderBy('id')
            ->paginate(25);
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('mailing_lists.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('mailing_lists.subheading') }}</p>
        </div>

        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
            @can(\App\Enums\Permission::ListsCreate->value)
                <x-button variant="primary" icon="plus" class="sm:order-last" :href="route('lists.create')" wire:navigate>
                    {{ __('mailing_lists.create') }}
                </x-button>
            @endcan

            <div class="w-full sm:w-72">
                <x-input
                    type="search"
                    name="search"
                    icon="magnifying-glass"
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('mailing_lists.search')"
                    :aria-label="__('mailing_lists.search')"
                />
            </div>
        </div>
    </div>

    <x-tabs :label="__('mailing_lists.filter')">
        <x-tabs.tab :current="! $showArchived" wire:click="showArchivedLists(false)">
            {{ __('mailing_lists.tabs.active') }}
            <span class="ms-1 text-neutral-400 dark:text-neutral-500">{{ $this->listCounts['active'] }}</span>
        </x-tabs.tab>
        <x-tabs.tab :current="$showArchived" wire:click="showArchivedLists(true)">
            {{ __('mailing_lists.tabs.archived') }}
            <span class="ms-1 text-neutral-400 dark:text-neutral-500">{{ $this->listCounts['archived'] }}</span>
        </x-tabs.tab>
    </x-tabs>

    <x-table :paginate="$this->mailingLists" wire:loading.class="opacity-60" wire:target="search, showArchivedLists, sort, gotoPage, nextPage, previousPage">
        <x-table.columns>
            <x-table.column sortable :sorted="$sortBy === 'name'" :direction="$sortDirection" wire:click="sort('name')">
                {{ __('mailing_lists.columns.name') }}
            </x-table.column>
            <x-table.column sortable :sorted="$sortBy === 'subscribers_count'" :direction="$sortDirection" wire:click="sort('subscribers_count')">
                {{ __('mailing_lists.columns.subscribers') }}
            </x-table.column>
            <x-table.column>{{ __('mailing_lists.columns.double_opt_in') }}</x-table.column>
            <x-table.column sortable :sorted="$sortBy === 'created_at'" :direction="$sortDirection" wire:click="sort('created_at')">
                {{ __('mailing_lists.columns.created_at') }}
            </x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('mailing_lists.edit') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->mailingLists as $mailingList)
                <x-table.row :key="$mailingList->id">
                    <x-table.cell class="whitespace-normal!">
                        <div class="flex items-center gap-2">
                            <a href="{{ route('lists.subscribers', $mailingList) }}" wire:navigate class="font-medium text-neutral-900 hover:text-accent-content hover:underline dark:text-neutral-100">{{ $mailingList->name }}</a>

                            @if ($mailingList->is_archived)
                                <x-badge>{{ __('mailing_lists.archived') }}</x-badge>
                            @endif
                        </div>

                        @if ($mailingList->description)
                            <p class="mt-0.5 line-clamp-1 max-w-md text-xs text-neutral-500 dark:text-neutral-400" title="{{ $mailingList->description }}">{{ $mailingList->description }}</p>
                        @endif
                    </x-table.cell>
                    <x-table.cell>{{ number_format($mailingList->subscribers_count, 0, ',', ' ') }}</x-table.cell>
                    <x-table.cell>
                        @if ($mailingList->requires_double_opt_in)
                            <x-badge color="accent">
                                <x-icon.shield-check class="size-3" />
                                {{ __('mailing_lists.double_opt_in.required') }}
                            </x-badge>
                        @else
                            <span class="text-neutral-400 dark:text-neutral-500">{{ __('mailing_lists.double_opt_in.not_required') }}</span>
                        @endif
                    </x-table.cell>
                    <x-table.cell>{{ $mailingList->created_at?->translatedFormat('Y. m. d.') }}</x-table.cell>
                    <x-table.cell align="end">
                        <div class="flex items-center justify-end gap-1">
                            <x-button size="sm" variant="ghost" icon="user-group" :href="route('lists.subscribers', $mailingList)" wire:navigate>
                                {{ __('mailing_lists.members.action') }}
                            </x-button>

                            @can(\App\Enums\Permission::ListsUpdate->value)
                                <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('lists.edit', $mailingList)" wire:navigate>
                                    {{ __('mailing_lists.edit') }}
                                </x-button>
                            @endcan

                            @can(\App\Enums\Permission::ListsDelete->value)
                                <x-button
                                    size="sm"
                                    variant="ghost"
                                    icon="trash"
                                    class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                    wire:click="confirmDelete('{{ $mailingList->uuid }}')"
                                    :aria-label="__('mailing_lists.delete.button')"
                                    :title="__('mailing_lists.delete.button')"
                                    data-test="delete-list"
                                />
                            @endcan
                        </div>
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="5">
                    {{ $showArchived && $search === '' ? __('mailing_lists.empty_archived') : __('mailing_lists.empty') }}
                </x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @can(\App\Enums\Permission::ListsDelete->value)
        <x-modal.confirm
            name="delete-list"
            action="delete"
            :heading="__('mailing_lists.delete.heading')"
            :confirm-label="__('mailing_lists.delete.confirm')"
        >
            @if ($candidate = $this->deleteCandidate)
                {{ __('mailing_lists.delete.message', ['name' => $candidate->name, 'count' => number_format($candidate->subscribers_count, 0, ',', ' ')]) }}

                @if ($candidate->subscription_forms_count > 0)
                    <span class="mt-2 block font-medium text-red-600 dark:text-red-400">{{ trans_choice('mailing_lists.delete.forms_warning', $candidate->subscription_forms_count, ['count' => $candidate->subscription_forms_count]) }}</span>
                @endif
            @endif
        </x-modal.confirm>
    @endcan
</div>
