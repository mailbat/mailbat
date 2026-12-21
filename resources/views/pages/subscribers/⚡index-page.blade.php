<?php

use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Models\Subscriber;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Flux\Flux;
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
    private const array SORTABLE_COLUMNS = ['name', 'email', 'created_at'];

    #[Url(except: '')]
    public string $search = '';

    /**
     * The status to list, or an empty string for every status.
     */
    #[Url(except: '')]
    public string $status = '';

    #[Url(except: 'created_at')]
    public string $sortBy = 'created_at';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    /**
     * The uuid of the subscriber the delete confirmation is open for.
     */
    public ?string $subscriberToDelete = null;

    public function mount(): void
    {
        Head::title(__('subscribers.meta.title'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * List the subscribers of the given status, or every subscriber for an empty string.
     */
    public function filterByStatus(string $status): void
    {
        $this->status = SubscriberStatus::tryFrom($status)?->value ?? '';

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
            $this->sortDirection = $column === 'created_at' ? 'desc' : 'asc';
        }

        $this->resetPage();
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

        Flux::toast(variant: 'success', text: __('subscribers.messages.deleted'));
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
        return Subscriber::query()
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
        $status = SubscriberStatus::tryFrom($this->status);
        $sortBy = in_array($this->sortBy, self::SORTABLE_COLUMNS, true) ? $this->sortBy : 'created_at';
        $sortDirection = $this->sortDirection === 'asc' ? 'asc' : 'desc';
        $search = trim($this->search);

        return Subscriber::query()
            ->when($status, fn (Builder $query, SubscriberStatus $status) => $query->where('status', $status))
            // Every word has to match the name or the email address, so "Kiss Anna" finds Anna Kiss on any database.
            ->when($search !== '', function (Builder $query) use ($search): void {
                foreach (preg_split('/\s+/', $search) ?: [] as $word) {
                    $like = '%'.$word.'%';

                    $query->where(fn (Builder $query) => $query
                        ->where('email', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like));
                }
            })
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
            @can(\App\Enums\Permission::SubscribersCreate->value)
                <x-button icon="arrow-up-tray" class="sm:order-last" :href="route('subscribers.import')" wire:navigate>
                    {{ __('subscribers.import') }}
                </x-button>
                <x-button variant="primary" icon="plus" class="sm:order-last" :href="route('subscribers.create')" wire:navigate>
                    {{ __('subscribers.create') }}
                </x-button>
            @endcan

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

    <x-table :paginate="$this->subscribers" wire:loading.class="opacity-60" wire:target="search, status, filterByStatus, sort, gotoPage, nextPage, previousPage">
        <x-table.columns>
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
                    <x-table.cell>{{ $subscriber->created_at?->translatedFormat('Y. m. d.') }}</x-table.cell>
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
                <x-table.empty colspan="6">{{ __('subscribers.empty') }}</x-table.empty>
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
</div>
