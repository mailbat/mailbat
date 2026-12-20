<?php

use App\Enums\Permission;
use App\Models\MailingList;
use App\Models\Subscriber;
use Flux\Flux;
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
     * The most candidates the add dialog lists at once.
     */
    public const int CANDIDATE_LIMIT = 20;

    public MailingList $mailingList;

    #[Url(except: '')]
    public string $search = '';

    /**
     * The search of the add dialog.
     */
    public string $candidateSearch = '';

    /**
     * The uuids of the subscribers selected in the add dialog.
     *
     * @var list<string>
     */
    public array $selectedSubscribers = [];

    /**
     * The uuid of the member the remove confirmation is open for.
     */
    public ?string $subscriberToRemove = null;

    public function mount(MailingList $mailingList): void
    {
        $this->mailingList = $mailingList;

        Head::title($mailingList->name.' – '.__('mailing_lists.members.meta.title'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * Open the add dialog with an empty search and selection.
     */
    public function openAddDialog(): void
    {
        $this->authorize(Permission::ListsUpdate->value);

        $this->reset('candidateSearch', 'selectedSubscribers');
        $this->resetValidation();

        $this->dispatch('open-modal', name: 'add-subscribers');
    }

    public function addSelectedSubscribers(): void
    {
        $this->authorize(Permission::ListsUpdate->value);

        $this->validate([
            'selectedSubscribers' => ['required', 'array'],
            'selectedSubscribers.*' => ['string', Rule::exists('subscribers', 'uuid')],
        ]);

        $subscriberIds = Subscriber::query()->whereIn('uuid', $this->selectedSubscribers)->pluck('id');
        $attachedIds = $this->mailingList->subscribers()->syncWithoutDetaching($subscriberIds)['attached'];

        $this->reset('candidateSearch', 'selectedSubscribers');
        unset($this->members, $this->memberCount);

        $this->dispatch('close-modal', name: 'add-subscribers');

        Flux::toast(variant: 'success', text: __('mailing_lists.members.add.added', ['count' => count($attachedIds)]));
    }

    /**
     * Open the remove confirmation for a member of the list.
     */
    public function confirmRemove(string $uuid): void
    {
        $this->authorize(Permission::ListsUpdate->value);

        $this->subscriberToRemove = $this->mailingList->subscribers()->where('uuid', $uuid)->firstOrFail()->uuid;

        $this->dispatch('open-modal', name: 'remove-subscriber');
    }

    public function removeSubscriber(): void
    {
        $this->authorize(Permission::ListsUpdate->value);

        $subscriber = $this->mailingList->subscribers()->where('uuid', $this->subscriberToRemove)->firstOrFail();
        $this->mailingList->subscribers()->detach($subscriber);

        $this->subscriberToRemove = null;
        unset($this->members, $this->memberCount);

        // Removing the only member of the last page would leave an empty page behind.
        if ($this->members->isEmpty() && $this->getPage() > 1) {
            $this->previousPage();
        }

        Flux::toast(variant: 'success', text: __('mailing_lists.members.remove.removed'));
    }

    #[Computed]
    public function canUpdate(): bool
    {
        return (bool) auth()->user()?->can(Permission::ListsUpdate->value);
    }

    #[Computed]
    public function memberCount(): int
    {
        return $this->mailingList->subscribers()->count();
    }

    /**
     * @return LengthAwarePaginator<int, Subscriber>
     */
    #[Computed]
    public function members(): LengthAwarePaginator
    {
        $members = $this->mailingList->subscribers();

        // The search goes on the underlying query; paginating through the relation keeps the pivot (the date added).
        $this->searchSubscribers($members->getQuery(), $this->search);

        return $members
            ->orderByPivot('created_at', 'desc')
            ->orderBy('subscribers.id', 'desc')
            ->paginate(25);
    }

    /**
     * The subscribers not on the list yet that match the add dialog's search.
     *
     * @return Collection<int, Subscriber>
     */
    #[Computed]
    public function candidates(): Collection
    {
        return $this->searchSubscribers(Subscriber::query(), $this->candidateSearch)
            ->whereDoesntHave('mailingLists', fn (Builder $query) => $query->whereKey($this->mailingList->getKey()))
            ->orderBy('email')
            ->limit(self::CANDIDATE_LIMIT + 1)
            ->get();
    }

    /**
     * The email address of the member the remove confirmation is open for.
     */
    #[Computed]
    public function subscriberToRemoveEmail(): ?string
    {
        return $this->subscriberToRemove
            ? Subscriber::where('uuid', $this->subscriberToRemove)->value('email')
            : null;
    }

    /**
     * Every word of the search has to match the name or the email address.
     *
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    private function searchSubscribers(Builder $query, string $search): Builder
    {
        foreach (preg_split('/\s+/', trim($search)) ?: [] as $word) {
            if ($word === '') {
                continue;
            }

            $like = '%'.$word.'%';

            $query->where(fn (Builder $query) => $query
                ->where('subscribers.email', 'like', $like)
                ->orWhere('subscribers.first_name', 'like', $like)
                ->orWhere('subscribers.last_name', 'like', $like));
        }

        return $query;
    }
};
?>

<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('lists.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('mailing_lists.back') }}
        </a>

        <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ $mailingList->name }}</h1>

                    @if ($mailingList->requires_double_opt_in)
                        <x-badge color="accent">
                            <x-icon.shield-check class="size-3" />
                            {{ __('mailing_lists.columns.double_opt_in') }}
                        </x-badge>
                    @endif

                    @if ($mailingList->is_archived)
                        <x-badge>{{ __('mailing_lists.archived') }}</x-badge>
                    @endif
                </div>

                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    {{ __('mailing_lists.members.count', ['count' => number_format($this->memberCount, 0, ',', ' ')]) }}
                    @if ($mailingList->description)
                        · {{ $mailingList->description }}
                    @endif
                </p>
            </div>

            <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
                @if ($this->canUpdate)
                    <x-button variant="primary" icon="plus" class="sm:order-last" wire:click="openAddDialog">
                        {{ __('mailing_lists.members.add.button') }}
                    </x-button>
                @endif

                <div class="w-full sm:w-72">
                    <x-input
                        type="search"
                        name="search"
                        icon="magnifying-glass"
                        wire:model.live.debounce.300ms="search"
                        :placeholder="__('mailing_lists.members.search')"
                        :aria-label="__('mailing_lists.members.search')"
                    />
                </div>
            </div>
        </div>
    </div>

    <x-table :paginate="$this->members" wire:loading.class="opacity-60" wire:target="search, gotoPage, nextPage, previousPage">
        <x-table.columns>
            <x-table.column>{{ __('mailing_lists.members.columns.name') }}</x-table.column>
            <x-table.column>{{ __('mailing_lists.members.columns.email') }}</x-table.column>
            <x-table.column>{{ __('mailing_lists.members.columns.status') }}</x-table.column>
            <x-table.column>{{ __('mailing_lists.members.columns.added_at') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('mailing_lists.members.remove.button') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->members as $subscriber)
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
                    <x-table.cell>{{ $subscriber->pivot?->created_at?->translatedFormat('Y. m. d. H:i') }}</x-table.cell>
                    <x-table.cell align="end">
                        @if ($this->canUpdate)
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="x-mark"
                                class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="confirmRemove('{{ $subscriber->uuid }}')"
                                :aria-label="__('mailing_lists.members.remove.button')"
                                :title="__('mailing_lists.members.remove.button')"
                            />
                        @endif
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="5">
                    {{ trim($search) === '' ? __('mailing_lists.members.empty') : __('mailing_lists.members.empty_search') }}
                </x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @if ($this->canUpdate)
        <x-modal name="add-subscribers" :heading="__('mailing_lists.members.add.heading')" max-width="max-w-xl">
            <div class="flex flex-col gap-3">
                <x-input
                    type="search"
                    name="candidateSearch"
                    icon="magnifying-glass"
                    wire:model.live.debounce.300ms="candidateSearch"
                    :placeholder="__('mailing_lists.members.add.search')"
                    :aria-label="__('mailing_lists.members.add.search')"
                />

                <div class="max-h-80 divide-y divide-neutral-200 overflow-y-auto rounded-lg border border-neutral-200 dark:divide-neutral-800 dark:border-neutral-800" role="group" aria-label="{{ __('mailing_lists.members.add.heading') }}">
                    @forelse ($this->candidates->take($this::CANDIDATE_LIMIT) as $candidate)
                        <div wire:key="candidate-{{ $candidate->uuid }}" class="px-3 py-2.5">
                            <x-checkbox
                                id="candidate-{{ $candidate->uuid }}"
                                wire:model.live="selectedSubscribers"
                                value="{{ $candidate->uuid }}"
                                :label="$candidate->fullName() ? $candidate->fullName().' – '.$candidate->email : $candidate->email"
                            />
                        </div>
                    @empty
                        <p class="px-3 py-6 text-center text-neutral-500 dark:text-neutral-400">{{ __('mailing_lists.members.add.empty') }}</p>
                    @endforelse
                </div>

                @if ($this->candidates->count() > $this::CANDIDATE_LIMIT)
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('mailing_lists.members.add.limited', ['count' => $this::CANDIDATE_LIMIT]) }}</p>
                @endif

                @error('selectedSubscribers')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
                @error('selectedSubscribers.*')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>

            <x-slot:footer class="sm:justify-between!">
                <div class="flex items-center gap-3 text-sm text-neutral-500 dark:text-neutral-400">
                    @if ($selectedSubscribers !== [])
                        <span>{{ __('mailing_lists.members.add.selected', ['count' => count($selectedSubscribers)]) }}</span>
                        <button type="button" wire:click="$set('selectedSubscribers', [])" class="cursor-pointer font-medium hover:text-neutral-900 dark:hover:text-neutral-100">
                            {{ __('mailing_lists.members.add.clear') }}
                        </button>
                    @endif
                </div>

                <div class="flex flex-col-reverse gap-3 sm:flex-row">
                    <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                    <x-button
                        variant="primary"
                        wire:click="addSelectedSubscribers"
                        wire:loading.attr="disabled"
                        wire:target="addSelectedSubscribers"
                        :disabled="$selectedSubscribers === []"
                    >
                        {{ __('mailing_lists.members.add.confirm') }}
                        @if ($selectedSubscribers !== [])
                            ({{ count($selectedSubscribers) }})
                        @endif
                    </x-button>
                </div>
            </x-slot:footer>
        </x-modal>

        <x-modal.confirm
            name="remove-subscriber"
            action="removeSubscriber"
            :heading="__('mailing_lists.members.remove.heading')"
            :confirm-label="__('mailing_lists.members.remove.confirm')"
        >
            {{ __('mailing_lists.members.remove.message', ['email' => $this->subscriberToRemoveEmail, 'list' => $mailingList->name]) }}
        </x-modal.confirm>
    @endif
</div>
