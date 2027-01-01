<?php

use App\Enums\ConsentSource;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Livewire\Toast;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\Subscriber;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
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
    private const array SORTABLE_COLUMNS = ['name', 'email', 'created_at'];

    #[Url(except: '')]
    public string $search = '';

    /**
     * The status to list, or an empty string for every status.
     */
    #[Url(except: '')]
    public string $status = '';

    /**
     * The uuid of the segment to narrow the list to, or an empty string for none. Every status is listed, so a
     * segment with a status condition (see SegmentField::Status) can be looked at here.
     */
    #[Url(except: '')]
    public string $segment = '';

    #[Url(except: 'created_at')]
    public string $sortBy = 'created_at';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    /**
     * The uuid of the subscriber the delete confirmation is open for.
     */
    public ?string $subscriberToDelete = null;

    /**
     * The uuids of the subscribers ticked in the table, kept while paging.
     *
     * @var list<string>
     */
    public array $selected = [];

    /**
     * Whether the bulk actions apply to every subscriber matching the search and the status, not only the ticked ones.
     */
    public bool $selectsAllMatching = false;

    /**
     * The uuid of the list chosen in the add to / remove from list dialogs.
     */
    public string $bulkList = '';

    /**
     * The status chosen in the status dialog.
     */
    public string $bulkStatus = '';

    public function mount(): void
    {
        Head::title(__('subscribers.meta.title'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedSegment(): void
    {
        unset($this->chosenSegment, $this->statusCounts);
        $this->resetPage();
        $this->clearSelection();
    }

    /**
     * The segments to choose from, keyed by uuid.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function segments(): array
    {
        return Segment::query()->orderBy('name')->pluck('name', 'uuid')->all();
    }

    /**
     * The segment the list is narrowed to. An unknown uuid (the URL can be tampered with) narrows it to nobody.
     */
    #[Computed]
    public function chosenSegment(): ?Segment
    {
        if ($this->segment === '') {
            return null;
        }

        return Segment::query()->where('uuid', $this->segment)->first() ?? new Segment(['conditions' => []]);
    }

    public function updatedSelected(): void
    {
        $this->selectsAllMatching = false;
    }

    /**
     * List the subscribers of the given status, or every subscriber for an empty string.
     */
    public function filterByStatus(string $status): void
    {
        $this->status = SubscriberStatus::tryFrom($status)?->value ?? '';

        $this->resetPage();
        $this->clearSelection();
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
            $this->sortDirection = $column === 'created_at' ? 'desc' : 'asc';
        }

        $this->resetPage();
    }

    public function clearSelection(): void
    {
        $this->selected = [];
        $this->selectsAllMatching = false;
        unset($this->isPageSelected, $this->selectedCount);
    }

    /**
     * Tick every subscriber of the shown page, or untick them when they are all ticked already.
     */
    public function togglePage(): void
    {
        $uuids = $this->subscribers->pluck('uuid')->all();

        $this->selected = $this->isPageSelected
            ? array_values(array_diff($this->selected, $uuids))
            : array_values(array_unique([...$this->selected, ...$uuids]));
        $this->selectsAllMatching = false;
        unset($this->isPageSelected, $this->selectedCount);
    }

    /**
     * Apply the bulk actions to every subscriber matching the search and the status.
     */
    public function selectAllMatching(): void
    {
        $this->selectsAllMatching = true;
        unset($this->selectedCount);
    }

    /**
     * Open one of the bulk action dialogs: "add-list", "remove-list", "status" or "delete".
     */
    public function openBulkDialog(string $dialog): void
    {
        $this->authorize(match ($dialog) {
            'add-list', 'remove-list' => Permission::ListsUpdate->value,
            'status' => Permission::SubscribersUpdate->value,
            'delete' => Permission::SubscribersDelete->value,
            default => abort(404),
        });

        $this->reset('bulkList', 'bulkStatus');
        $this->resetValidation();

        $this->dispatch('open-modal', name: 'bulk-'.$dialog);
    }

    /**
     * Put the selected subscribers on the chosen list, recording the user as the source of the consent.
     */
    public function addSelectedToList(): void
    {
        $this->authorize(Permission::ListsUpdate->value);

        $mailingList = $this->chosenList();
        $membership = ConsentSource::Admin->membership(auth()->user()->name, request()->ip());
        $count = 0;

        $this->selectedQuery()->chunkById(500, function (Collection $subscribers) use ($mailingList, $membership, &$count): void {
            // Only the new members are attached: the record of consent of the ones already on the list stays as it is.
            $newIds = $subscribers->modelKeys();
            $newIds = array_diff($newIds, $mailingList->subscribers()->whereIn('subscribers.id', $newIds)->pluck('subscribers.id')->all());

            $mailingList->subscribers()->attach(array_fill_keys($newIds, $membership));
            $count += count($newIds);
        });

        $this->finishBulkAction(__('subscribers.bulk.added', ['count' => $count, 'list' => $mailingList->name]), 'bulk-add-list');
    }

    /**
     * Take the selected subscribers off the chosen list. The subscribers themselves stay.
     */
    public function removeSelectedFromList(): void
    {
        $this->authorize(Permission::ListsUpdate->value);

        $mailingList = $this->chosenList();
        $count = 0;

        $this->selectedQuery()->chunkById(500, function (Collection $subscribers) use ($mailingList, &$count): void {
            $count += $mailingList->subscribers()->detach($subscribers->modelKeys());
        });

        $this->finishBulkAction(__('subscribers.bulk.removed', ['count' => $count, 'list' => $mailingList->name]), 'bulk-remove-list');
    }

    /**
     * Set the status of the selected subscribers. Unsubscribing or bouncing one also takes them out of the campaigns
     * they are on their way in, as it does anywhere else.
     */
    public function changeSelectedStatus(): void
    {
        $this->authorize(Permission::SubscribersUpdate->value);

        $this->validate(['bulkStatus' => ['required', Rule::enum(SubscriberStatus::class)]], attributes: ['bulkStatus' => __('subscribers.columns.status')]);

        $status = SubscriberStatus::from($this->bulkStatus);
        $count = 0;

        $this->selectedQuery()->chunkById(500, function (Collection $subscribers) use ($status, &$count): void {
            foreach ($subscribers as $subscriber) {
                if ($subscriber->status === $status) {
                    continue;
                }

                $wasUnsubscribed = $subscriber->status === SubscriberStatus::Unsubscribed;

                match ($status) {
                    SubscriberStatus::Unsubscribed => $subscriber->unsubscribe(),
                    SubscriberStatus::Bounced => $subscriber->markBounced(),
                    default => $subscriber->update(['status' => $status]),
                };

                // Subscribed again by the user: every list the subscriber had unsubscribed from sends them mail again.
                if ($wasUnsubscribed && $status !== SubscriberStatus::Bounced) {
                    $subscriber->resumeMemberships();
                }

                $count++;
            }
        });

        $this->finishBulkAction(__('subscribers.bulk.status_changed', ['count' => $count, 'status' => $status->label()]), 'bulk-status');
    }

    /**
     * Delete the selected subscribers, one by one, so everything kept about them goes too.
     */
    public function deleteSelected(): void
    {
        $this->authorize(Permission::SubscribersDelete->value);

        $count = 0;

        $this->selectedQuery()->chunkById(500, function (Collection $subscribers) use (&$count): void {
            foreach ($subscribers as $subscriber) {
                $subscriber->delete();
                $count++;
            }
        });

        $this->finishBulkAction(__('subscribers.bulk.deleted', ['count' => $count]), 'bulk-delete');
    }

    /**
     * The list chosen in a dialog: an existing one that is not archived.
     */
    private function chosenList(): MailingList
    {
        $this->validate([
            'bulkList' => ['required', Rule::exists('mailing_lists', 'uuid')->where('is_archived', false)],
        ], attributes: ['bulkList' => __('subscribers.bulk.list')]);

        return MailingList::query()->where('uuid', $this->bulkList)->firstOrFail();
    }

    private function finishBulkAction(string $message, string $dialog): void
    {
        $this->clearSelection();
        $this->reset('bulkList', 'bulkStatus');
        unset($this->subscribers, $this->statusCounts, $this->isPageSelected, $this->selectedCount);

        // Deleting or filtering away the only rows of the last page would leave an empty page behind.
        if ($this->subscribers->isEmpty() && $this->getPage() > 1) {
            $this->previousPage();
        }

        $this->dispatch('close-modal', name: $dialog);

        Toast::success($message);
    }

    /**
     * The subscribers the bulk actions apply to.
     *
     * @return Builder<Subscriber>
     */
    private function selectedQuery(): Builder
    {
        return $this->selectsAllMatching
            ? $this->filteredQuery()
            : Subscriber::query()->whereIn('uuid', $this->selected);
    }

    /**
     * The subscribers matching the search and the status.
     *
     * @return Builder<Subscriber>
     */
    private function filteredQuery(): Builder
    {
        // URL parameters can be tampered with, so only known values reach the query.
        $status = SubscriberStatus::tryFrom($this->status);

        return $this->inChosenSegment(Subscriber::query())
            ->when($status, fn (Builder $query, SubscriberStatus $status) => $query->where('status', $status))
            ->search(trim($this->search));
    }

    /**
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    private function inChosenSegment(Builder $query): Builder
    {
        return is_null($this->chosenSegment) ? $query : $this->chosenSegment->constrain($query);
    }

    /**
     * Whether every subscriber of the shown page is ticked.
     */
    #[Computed]
    public function isPageSelected(): bool
    {
        $uuids = $this->subscribers->pluck('uuid');

        return $uuids->isNotEmpty() && $uuids->diff($this->selected)->isEmpty();
    }

    /**
     * How many subscribers the bulk actions would apply to.
     */
    #[Computed]
    public function selectedCount(): int
    {
        return $this->selectsAllMatching ? $this->subscribers->total() : count($this->selected);
    }

    /**
     * The lists a subscriber can be put on.
     *
     * @return Collection<int, MailingList>
     */
    #[Computed]
    public function bulkLists(): Collection
    {
        return MailingList::query()->where('is_archived', false)->orderBy('name')->get();
    }

    /**
     * Open the delete confirmation for the subscriber.
     */
    public function confirmDelete(string $uuid): void
    {
        $this->authorize(Permission::SubscribersDelete->value);

        $this->subscriberToDelete = Subscriber::where('uuid', $uuid)->firstOrFail()->uuid;

        $this->dispatch('open-modal', name: 'delete-subscriber');
    }

    public function deleteSubscriber(): void
    {
        $this->authorize(Permission::SubscribersDelete->value);

        Subscriber::where('uuid', $this->subscriberToDelete)->firstOrFail()->delete();

        $this->subscriberToDelete = null;
        unset($this->subscribers, $this->statusCounts);

        // Deleting the only subscriber of the last page would leave an empty page behind.
        if ($this->subscribers->isEmpty() && $this->getPage() > 1) {
            $this->previousPage();
        }

        Toast::success(__('subscribers.messages.deleted'));
    }

    /**
     * The email address of the subscriber the delete confirmation is open for.
     */
    #[Computed]
    public function subscriberToDeleteEmail(): ?string
    {
        return $this->subscriberToDelete
            ? Subscriber::where('uuid', $this->subscriberToDelete)->value('email')
            : null;
    }

    /**
     * The number of subscribers in each status, keyed by status value.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function statusCounts(): array
    {
        return $this->inChosenSegment(Subscriber::query())
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @return LengthAwarePaginator<int, Subscriber>
     */
    #[Computed]
    public function subscribers(): LengthAwarePaginator
    {
        // URL parameters can be tampered with, so only known values reach the query.
        $sortBy = in_array($this->sortBy, self::SORTABLE_COLUMNS, true) ? $this->sortBy : 'created_at';
        $sortDirection = $this->sortDirection === 'asc' ? 'asc' : 'desc';

        return $this->filteredQuery()
            ->when(
                $sortBy === 'name',
                fn (Builder $query) => $query->orderBy('last_name', $sortDirection)->orderBy('first_name', $sortDirection),
                fn (Builder $query) => $query->orderBy($sortBy, $sortDirection),
            )
            ->orderBy('id', $sortDirection)
            ->paginate(25);
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscribers.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscribers.subheading') }}</p>
        </div>

        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
            @can(\App\Enums\Permission::SubscribersExport->value)
                <x-export-menu class="sm:order-last" :href="route('subscribers.export', array_filter(['status' => $status, 'search' => trim($search)]))" />
            @endcan

            @can(\App\Enums\Permission::SubscribersCreate->value)
                <x-button icon="arrow-up-tray" class="sm:order-last" :href="route('subscribers.import')" wire:navigate>
                    {{ __('subscribers.import') }}
                </x-button>
                <x-button variant="primary" icon="plus" class="sm:order-last" :href="route('subscribers.create')" wire:navigate>
                    {{ __('subscribers.create') }}
                </x-button>
            @endcan

            @if ($this->segments !== [])
                <div class="w-full sm:w-56">
                    <x-select
                        name="segment"
                        wire:model.live="segment"
                        :aria-label="__('subscribers.segment_filter')"
                        :placeholder="__('subscribers.all_segments')"
                        :options="$this->segments"
                        data-test="segment-filter"
                    />
                </div>
            @endif

            <div class="w-full sm:w-72">
                <x-input
                    type="search"
                    name="search"
                    icon="magnifying-glass"
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('subscribers.search')"
                    :aria-label="__('subscribers.search')"
                />
            </div>
        </div>
    </div>

    <x-tabs :label="__('subscribers.filter')">
        <x-tabs.tab :current="$status === ''" wire:click="filterByStatus('')">
            {{ __('subscribers.all') }}
            <span class="ms-1 text-neutral-400 dark:text-neutral-500">{{ array_sum($this->statusCounts) }}</span>
        </x-tabs.tab>

        @foreach (\App\Enums\SubscriberStatus::cases() as $statusCase)
            <x-tabs.tab wire:key="status-tab-{{ $statusCase->value }}" :current="$status === $statusCase->value" wire:click="filterByStatus('{{ $statusCase->value }}')">
                {{ $statusCase->label() }}
                <span class="ms-1 text-neutral-400 dark:text-neutral-500">{{ $this->statusCounts[$statusCase->value] ?? 0 }}</span>
            </x-tabs.tab>
        @endforeach
    </x-tabs>

    @php
        $canBulkEdit = auth()->user()->canAny([
            \App\Enums\Permission::ListsUpdate->value,
            \App\Enums\Permission::SubscribersUpdate->value,
            \App\Enums\Permission::SubscribersDelete->value,
        ]);
    @endphp

    @if ($canBulkEdit && $this->selectedCount > 0)
        <div class="flex flex-col gap-3 rounded-xl border border-accent/40 bg-accent/5 px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between" data-test="bulk-bar">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-neutral-900 dark:text-neutral-100">
                <span class="font-medium">{{ __('subscribers.bulk.selected', ['count' => number_format($this->selectedCount, 0, ',', ' ')]) }}</span>

                @if (! $selectsAllMatching && $this->isPageSelected && $this->subscribers->total() > count($selected))
                    <button type="button" wire:click="selectAllMatching" class="cursor-pointer font-medium text-accent hover:underline" data-test="select-all-matching">
                        {{ __('subscribers.bulk.select_all', ['count' => number_format($this->subscribers->total(), 0, ',', ' ')]) }}
                    </button>
                @endif

                <button type="button" wire:click="clearSelection" class="cursor-pointer text-neutral-500 hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
                    {{ __('subscribers.bulk.clear') }}
                </button>
            </div>

            <x-dropdown align="end" width="w-64">
                <x-slot:trigger class="justify-center border border-neutral-200 bg-white px-4 py-2 text-sm font-medium text-neutral-900 shadow-xs hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-100 dark:hover:bg-neutral-800" data-test="bulk-menu-button">
                    {{ __('subscribers.bulk.actions') }}
                    <x-icon.chevron-down class="size-4 text-neutral-500 dark:text-neutral-400" />
                </x-slot:trigger>

                @can(\App\Enums\Permission::ListsUpdate->value)
                    <x-dropdown.item icon="plus" wire:click="openBulkDialog('add-list')">{{ __('subscribers.bulk.add_to_list') }}</x-dropdown.item>
                    <x-dropdown.item icon="minus" wire:click="openBulkDialog('remove-list')">{{ __('subscribers.bulk.remove_from_list') }}</x-dropdown.item>
                @endcan
                @can(\App\Enums\Permission::SubscribersUpdate->value)
                    <x-dropdown.item icon="flag" wire:click="openBulkDialog('status')">{{ __('subscribers.bulk.change_status') }}</x-dropdown.item>
                @endcan
                @can(\App\Enums\Permission::SubscribersDelete->value)
                    <x-dropdown.separator />
                    <x-dropdown.item icon="trash" variant="danger" wire:click="openBulkDialog('delete')">{{ __('subscribers.bulk.delete') }}</x-dropdown.item>
                @endcan
            </x-dropdown>
        </div>
    @endif

    <x-table :paginate="$this->subscribers" wire:loading.class="opacity-60" wire:target="search, status, segment, filterByStatus, sort, gotoPage, nextPage, previousPage">
        <x-table.columns>
            @if ($canBulkEdit)
                <x-table.column class="w-10">
                    <x-checkbox id="select-page" :checked="$this->isPageSelected" wire:click="togglePage" :aria-label="__('subscribers.bulk.select_page')" />
                </x-table.column>
            @endif
            <x-table.column sortable :sorted="$sortBy === 'name'" :direction="$sortDirection" wire:click="sort('name')">
                {{ __('subscribers.columns.name') }}
            </x-table.column>
            <x-table.column sortable :sorted="$sortBy === 'email'" :direction="$sortDirection" wire:click="sort('email')">
                {{ __('subscribers.columns.email') }}
            </x-table.column>
            <x-table.column>{{ __('subscribers.columns.status') }}</x-table.column>
            <x-table.column>{{ __('subscribers.columns.attributes') }}</x-table.column>
            <x-table.column sortable :sorted="$sortBy === 'created_at'" :direction="$sortDirection" wire:click="sort('created_at')">
                {{ __('subscribers.columns.created_at') }}
            </x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('subscribers.edit') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->subscribers as $subscriber)
                @php
                    $customAttributes = $subscriber->attributes ?? [];
                    $shownAttributes = array_slice($customAttributes, 0, 2, true);
                @endphp

                <x-table.row :key="$subscriber->id">
                    @if ($canBulkEdit)
                        <x-table.cell>
                            <x-checkbox id="select-{{ $subscriber->uuid }}" wire:model.live="selected" value="{{ $subscriber->uuid }}" :aria-label="__('subscribers.bulk.select_one', ['email' => $subscriber->email])" />
                        </x-table.cell>
                    @endif
                    <x-table.cell variant="strong">
                        @if ($subscriber->fullName())
                            {{ $subscriber->fullName() }}
                        @else
                            <span class="font-normal text-neutral-400 dark:text-neutral-500">&ndash;</span>
                        @endif
                    </x-table.cell>
                    <x-table.cell>{{ $subscriber->email }}</x-table.cell>
                    <x-table.cell>
                        <x-badge :color="$subscriber->status->color()">{{ $subscriber->status->label() }}</x-badge>
                    </x-table.cell>
                    <x-table.cell>
                        <div class="flex flex-wrap items-center gap-1">
                            @forelse ($shownAttributes as $attributeKey => $attributeValue)
                                <x-badge class="max-w-48" title="{{ $attributeKey }}: {{ is_scalar($attributeValue) ? $attributeValue : json_encode($attributeValue, JSON_UNESCAPED_UNICODE) }}">
                                    <span class="text-neutral-500 dark:text-neutral-400">{{ $attributeKey }}:</span>
                                    <span class="truncate">{{ is_scalar($attributeValue) ? $attributeValue : json_encode($attributeValue, JSON_UNESCAPED_UNICODE) }}</span>
                                </x-badge>
                            @empty
                                <span class="text-neutral-400 dark:text-neutral-500">&ndash;</span>
                            @endforelse

                            @if (count($customAttributes) > count($shownAttributes))
                                <span class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('subscribers.more_attributes', ['count' => count($customAttributes) - count($shownAttributes)]) }}</span>
                            @endif
                        </div>
                    </x-table.cell>
                    <x-table.cell>{{ $subscriber->created_at?->translatedFormat(__('formats.date')) }}</x-table.cell>
                    <x-table.cell align="end">
                        <div class="flex items-center justify-end gap-1">
                            @can(\App\Enums\Permission::SubscribersUpdate->value)
                                <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('subscribers.edit', $subscriber)" wire:navigate>
                                    {{ __('subscribers.edit') }}
                                </x-button>
                            @endcan

                            @can(\App\Enums\Permission::SubscribersDelete->value)
                                <x-button
                                    size="sm"
                                    variant="ghost"
                                    icon="trash"
                                    class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                    wire:click="confirmDelete('{{ $subscriber->uuid }}')"
                                    :aria-label="__('subscribers.delete.button')"
                                    :title="__('subscribers.delete.button')"
                                />
                            @endcan
                        </div>
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="{{ $canBulkEdit ? 7 : 6 }}">{{ __('subscribers.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @can(\App\Enums\Permission::SubscribersDelete->value)
        <x-modal.confirm
            name="delete-subscriber"
            action="deleteSubscriber"
            :heading="__('subscribers.delete.heading')"
            :confirm-label="__('subscribers.delete.confirm')"
        >
            {{ __('subscribers.delete.message', ['email' => $this->subscriberToDeleteEmail]) }}
        </x-modal.confirm>
    @endcan

    @can(\App\Enums\Permission::ListsUpdate->value)
        @foreach (['add-list' => ['addSelectedToList', 'add'], 'remove-list' => ['removeSelectedFromList', 'remove']] as $dialog => [$action, $kind])
            <x-modal name="bulk-{{ $dialog }}" :heading="__('subscribers.bulk.'.$kind.'_heading')">
                <div class="space-y-2">
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('subscribers.bulk.'.$kind.'_description', ['count' => number_format($this->selectedCount, 0, ',', ' ')]) }}</p>

                    <x-select
                        name="bulkList-{{ $kind }}"
                        wire:model="bulkList"
                        :label="__('subscribers.bulk.list')"
                        :placeholder="__('subscribers.bulk.choose_list')"
                        :options="$this->bulkLists->mapWithKeys(fn ($list) => [$list->uuid => $list->name])->all()"
                    />

                    @error('bulkList')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <x-slot:footer>
                    <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                    <x-button variant="primary" wire:click="{{ $action }}" wire:loading.attr="disabled" wire:target="{{ $action }}" data-test="bulk-{{ $dialog }}-confirm">
                        {{ __('subscribers.bulk.'.$kind.'_confirm') }}
                    </x-button>
                </x-slot:footer>
            </x-modal>
        @endforeach
    @endcan

    @can(\App\Enums\Permission::SubscribersUpdate->value)
        <x-modal name="bulk-status" :heading="__('subscribers.bulk.status_heading')">
            <div class="space-y-2">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('subscribers.bulk.status_description', ['count' => number_format($this->selectedCount, 0, ',', ' ')]) }}</p>

                <x-select
                    name="bulkStatus"
                    wire:model="bulkStatus"
                    :label="__('subscribers.columns.status')"
                    :placeholder="__('subscribers.bulk.choose_status')"
                    :options="collect(\App\Enums\SubscriberStatus::cases())->mapWithKeys(fn ($statusCase) => [$statusCase->value => $statusCase->label()])->all()"
                />

                <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('subscribers.bulk.status_note') }}</p>

                @error('bulkStatus')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                <x-button variant="primary" wire:click="changeSelectedStatus" wire:loading.attr="disabled" wire:target="changeSelectedStatus" data-test="bulk-status-confirm">
                    {{ __('subscribers.bulk.status_confirm') }}
                </x-button>
            </x-slot:footer>
        </x-modal>
    @endcan

    @can(\App\Enums\Permission::SubscribersDelete->value)
        <x-modal.confirm
            name="bulk-delete"
            action="deleteSelected"
            :heading="__('subscribers.bulk.delete_heading')"
            :confirm-label="__('subscribers.bulk.delete_confirm')"
        >
            {{ __('subscribers.bulk.delete_message', ['count' => number_format($this->selectedCount, 0, ',', ' ')]) }}
        </x-modal.confirm>
    @endcan
</div>
