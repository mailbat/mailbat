<?php

use App\Concerns\SchedulesCampaigns;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignEmail;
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
    use SchedulesCampaigns;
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

    /**
     * The uuid of the campaign the start confirmation is open for.
     */
    public ?string $campaignToStart = null;

    /**
     * The uuid of the campaign the schedule dialog is open for.
     */
    public ?string $campaignToSchedule = null;

    /**
     * The uuid of the campaign the stop confirmation is open for.
     */
    public ?string $campaignToStop = null;

    /**
     * The uuid of the campaign the delete confirmation is open for.
     */
    public ?string $campaignToDelete = null;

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

    #[Computed]
    public function canSend(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsSend->value);
    }

    /**
     * Whether a campaign of the table can be started, judged from the loaded email count and lists.
     */
    public function isStartable(Campaign $campaign): bool
    {
        return $campaign->status === CampaignStatus::Draft && $campaign->emails_count > 0 && $campaign->mailingLists->isNotEmpty();
    }

    /**
     * The campaign the start confirmation is open for, with the number of subscribers it would be sent to.
     *
     * @return array{name: string, type: string, subscribers: int}|null
     */
    #[Computed]
    public function startSummary(): ?array
    {
        $campaign = $this->campaignToStart ? Campaign::where('uuid', $this->campaignToStart)->first() : null;

        return $campaign ? ['name' => $campaign->name, 'type' => $campaign->type->value, 'subscribers' => $campaign->eligibleSubscribers()->count()] : null;
    }

    /**
     * Open the start confirmation for a campaign of the table.
     */
    public function confirmStart(string $uuid): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $this->campaignToStart = $this->findCampaign($uuid)->uuid;
        unset($this->startSummary);

        $this->dispatch('open-modal', name: 'start-campaign');
    }

    /**
     * Whether a campaign of the table can be given a start time: a broadcast that can be started.
     */
    public function isSchedulable(Campaign $campaign): bool
    {
        return $campaign->type === CampaignType::Broadcast && $this->isStartable($campaign);
    }

    /**
     * The campaign the schedule dialog is open for.
     */
    #[Computed]
    public function scheduleCandidate(): ?Campaign
    {
        return $this->campaignToSchedule ? Campaign::where('uuid', $this->campaignToSchedule)->first() : null;
    }

    /**
     * Open the schedule dialog for a campaign of the table, with its current start time (if any) in it.
     */
    public function openScheduleDialog(string $uuid): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $campaign = $this->findCampaign($uuid);

        if (! $campaign->canBeScheduled()) {
            Flux::toast(variant: 'danger', text: __('campaigns.schedule.requirements'));

            return;
        }

        $this->campaignToSchedule = $campaign->uuid;
        unset($this->scheduleCandidate);
        $this->fillScheduledAt($campaign);

        $this->dispatch('open-modal', name: 'schedule-campaign');
    }

    /**
     * Start the campaign of the dialog by itself at the entered time.
     */
    public function scheduleCampaign(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $campaign = $this->findCampaign((string) $this->campaignToSchedule);

        if (! $campaign->canBeScheduled()) {
            Flux::toast(variant: 'danger', text: __('campaigns.schedule.requirements'));

            return;
        }

        if (! $this->scheduleAtEnteredTime($campaign)) {
            return;
        }

        $this->campaignToSchedule = null;
        unset($this->campaigns, $this->scheduleCandidate);

        $this->dispatch('close-modal', name: 'schedule-campaign');

        Flux::toast(variant: 'success', text: __('campaigns.schedule.scheduled', ['date' => $campaign->scheduledAtLabel()]));
    }

    public function cancelSchedule(string $uuid): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $this->findCampaign($uuid)->cancelSchedule();
        unset($this->campaigns);

        Flux::toast(variant: 'success', text: __('campaigns.schedule.cancelled'));
    }

    public function startCampaign(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $campaign = $this->findCampaign((string) $this->campaignToStart);
        $this->campaignToStart = null;

        if (! $campaign->canBeStarted()) {
            Flux::toast(variant: 'danger', text: __('campaigns.lifecycle.start_requirements'));

            return;
        }

        $enrolledCount = $campaign->start();
        unset($this->campaigns);

        Flux::toast(variant: 'success', text: __('campaigns.lifecycle.started', ['count' => $enrolledCount]));
    }

    public function pauseCampaign(string $uuid): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $campaign = $this->findCampaign($uuid);

        if ($campaign->status === CampaignStatus::Active) {
            $campaign->pause();
            unset($this->campaigns);

            Flux::toast(variant: 'success', text: __('campaigns.lifecycle.paused'));
        }
    }

    public function resumeCampaign(string $uuid): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $campaign = $this->findCampaign($uuid);

        if ($campaign->status === CampaignStatus::Paused) {
            $campaign->resume();
            unset($this->campaigns);

            Flux::toast(variant: 'success', text: __('campaigns.lifecycle.resumed'));
        }
    }

    /**
     * The campaign the stop confirmation is open for, with the number of recipients still on their way.
     *
     * @return array{name: string, recipients: int}|null
     */
    #[Computed]
    public function stopSummary(): ?array
    {
        $campaign = $this->campaignToStop ? Campaign::where('uuid', $this->campaignToStop)->first() : null;

        return $campaign
            ? ['name' => $campaign->name, 'recipients' => $campaign->recipients()->where('status', CampaignRecipientStatus::Active)->count()]
            : null;
    }

    /**
     * Open the stop confirmation for a campaign of the table.
     */
    public function confirmStop(string $uuid): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $this->campaignToStop = $this->findCampaign($uuid)->uuid;
        unset($this->stopSummary);

        $this->dispatch('open-modal', name: 'stop-campaign');
    }

    public function stopCampaign(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $campaign = $this->findCampaign((string) $this->campaignToStop);
        $this->campaignToStop = null;

        if ($campaign->status->canBeStopped()) {
            $campaign->stop();
            unset($this->campaigns);

            Flux::toast(variant: 'success', text: __('campaigns.lifecycle.stopped'));
        }
    }

    /**
     * Make a draft copy of a campaign and open it.
     */
    public function duplicateCampaign(string $uuid): void
    {
        $this->authorize(Permission::CampaignsCreate->value);

        $copy = $this->findCampaign($uuid)->duplicate();

        Flux::toast(variant: 'success', text: __('campaigns.duplicate.done', ['name' => $copy->name]));
        $this->redirectRoute('campaigns.show', $copy, navigate: true);
    }

    /**
     * The campaign the delete confirmation is open for, with what its deletion takes away from the statistics.
     *
     * @return array{name: string, sent: int, opened: int, clicks: int}|null
     */
    #[Computed]
    public function deleteSummary(): ?array
    {
        $campaign = $this->campaignToDelete ? Campaign::where('uuid', $this->campaignToDelete)->first() : null;

        return $campaign ? [
            'name' => $campaign->name,
            'sent' => $campaign->deliveries()->count(),
            'opened' => $campaign->deliveries()->whereNotNull('opened_at')->count(),
            'clicks' => $campaign->clicks()->count(),
        ] : null;
    }

    /**
     * Open the delete confirmation for a campaign of the table.
     */
    public function confirmDelete(string $uuid): void
    {
        $this->authorize(Permission::CampaignsDelete->value);

        $campaign = $this->findCampaign($uuid);

        if (! $campaign->canBeDeleted()) {
            Flux::toast(variant: 'danger', text: __('campaigns.delete.running'));

            return;
        }

        $this->campaignToDelete = $campaign->uuid;
        unset($this->deleteSummary);

        $this->dispatch('open-modal', name: 'delete-campaign');
    }

    /**
     * Delete the campaign with its emails, recipients and statistics.
     */
    public function deleteCampaign(): void
    {
        $this->authorize(Permission::CampaignsDelete->value);

        $campaign = $this->findCampaign((string) $this->campaignToDelete);
        $this->campaignToDelete = null;

        // It may have been resumed since the confirmation opened.
        if (! $campaign->canBeDeleted()) {
            Flux::toast(variant: 'danger', text: __('campaigns.delete.running'));

            return;
        }

        $campaign->delete();
        unset($this->campaigns);

        Flux::toast(variant: 'success', text: __('campaigns.delete.deleted', ['name' => $campaign->name]));
    }

    private function findCampaign(string $uuid): Campaign
    {
        return Campaign::where('uuid', $uuid)->firstOrFail();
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
            <x-table.column>{{ __('campaigns.columns_type') }}</x-table.column>
            <x-table.column>{{ __('campaigns.columns_status') }}</x-table.column>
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
                    <x-table.cell>
                        <span title="{{ $campaign->type->description() }}">{{ __('campaigns.types.'.$campaign->type->value.'.short') }}</span>
                    </x-table.cell>
                    <x-table.cell>
                        @if ($campaign->isScheduled())
                            <x-badge color="accent" :title="$campaign->scheduledAtLabel()">{{ __('campaigns.schedule.badge') }}</x-badge>
                            <span class="mt-1 block text-xs text-neutral-500 dark:text-neutral-400">{{ $campaign->scheduledAtLabel() }}</span>
                        @else
                            <x-badge :color="$campaign->status->color()">{{ $campaign->status->label() }}</x-badge>
                        @endif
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
                            @if ($this->canSend)
                                @switch($campaign->status)
                                    @case(\App\Enums\CampaignStatus::Draft)
                                        <x-button
                                            size="sm"
                                            variant="ghost"
                                            icon="play"
                                            class="text-accent-content!"
                                            wire:click="confirmStart('{{ $campaign->uuid }}')"
                                            :disabled="! $this->isStartable($campaign)"
                                            :title="$this->isStartable($campaign) ? null : __('campaigns.lifecycle.start_requirements')"
                                        >
                                            {{ __('campaigns.lifecycle.start_short') }}
                                        </x-button>
                                        @break
                                    @case(\App\Enums\CampaignStatus::Active)
                                        <x-button size="sm" variant="ghost" icon="pause" wire:click="pauseCampaign('{{ $campaign->uuid }}')" wire:loading.attr="disabled" wire:target="pauseCampaign('{{ $campaign->uuid }}')">
                                            {{ __('campaigns.lifecycle.pause') }}
                                        </x-button>
                                        @break
                                    @case(\App\Enums\CampaignStatus::Paused)
                                        <x-button size="sm" variant="ghost" icon="play" class="text-accent-content!" wire:click="resumeCampaign('{{ $campaign->uuid }}')" wire:loading.attr="disabled" wire:target="resumeCampaign('{{ $campaign->uuid }}')">
                                            {{ __('campaigns.lifecycle.resume') }}
                                        </x-button>
                                        @break
                                @endswitch

                                @if ($campaign->status->canBeStopped())
                                    <x-button
                                        size="sm"
                                        variant="ghost"
                                        icon="stop"
                                        class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                        wire:click="confirmStop('{{ $campaign->uuid }}')"
                                    >
                                        {{ __('campaigns.lifecycle.stop') }}
                                    </x-button>
                                @endif
                            @endif

                            <x-button size="sm" variant="ghost" icon="queue-list" :href="route('campaigns.show', $campaign)" wire:navigate>
                                {{ __('campaigns.sequence') }}
                            </x-button>

                            @if ($campaign->status !== \App\Enums\CampaignStatus::Draft)
                                <x-button size="sm" variant="ghost" icon="chart-bar" :href="route('campaigns.stats', $campaign)" wire:navigate>
                                    {{ __('campaigns.stats_action') }}
                                </x-button>
                            @endif

                            @if (auth()->user()->canAny([\App\Enums\Permission::CampaignsUpdate->value, \App\Enums\Permission::CampaignsCreate->value, \App\Enums\Permission::CampaignsDelete->value]) || ($this->canSend && $campaign->type === \App\Enums\CampaignType::Broadcast && $campaign->status === \App\Enums\CampaignStatus::Draft))
                                <x-dropdown align="end" width="w-56" fixed>
                                    <x-slot:trigger class="p-2 text-neutral-500 hover:bg-neutral-100 hover:text-neutral-900 dark:text-neutral-400 dark:hover:bg-white/5 dark:hover:text-neutral-100" :aria-label="__('campaigns.actions_menu')" :title="__('campaigns.actions_menu')" data-test="campaign-actions">
                                        <x-icon.ellipsis-vertical class="size-5" />
                                    </x-slot:trigger>

                                    @can(\App\Enums\Permission::CampaignsUpdate->value)
                                        <x-dropdown.item icon="pencil-square" :href="route('campaigns.edit', $campaign)">
                                            {{ __('campaigns.edit') }}
                                        </x-dropdown.item>
                                    @endcan

                                    @if ($this->canSend && $campaign->type === \App\Enums\CampaignType::Broadcast && $campaign->status === \App\Enums\CampaignStatus::Draft)
                                        <x-dropdown.item
                                            icon="clock"
                                            wire:click="openScheduleDialog('{{ $campaign->uuid }}')"
                                            :disabled="! $this->isSchedulable($campaign)"
                                            :title="$this->isSchedulable($campaign) ? null : __('campaigns.lifecycle.start_requirements')"
                                            data-test="schedule-campaign"
                                        >
                                            {{ $campaign->isScheduled() ? __('campaigns.schedule.change') : __('campaigns.schedule.button') }}
                                        </x-dropdown.item>

                                        @if ($campaign->isScheduled())
                                            <x-dropdown.item icon="x-mark" wire:click="cancelSchedule('{{ $campaign->uuid }}')" data-test="cancel-schedule">
                                                {{ __('campaigns.schedule.cancel') }}
                                            </x-dropdown.item>
                                        @endif
                                    @endif

                                    @can(\App\Enums\Permission::CampaignsCreate->value)
                                        <x-dropdown.item icon="document-duplicate" wire:click="duplicateCampaign('{{ $campaign->uuid }}')" data-test="duplicate-campaign">
                                            {{ __('campaigns.duplicate.button') }}
                                        </x-dropdown.item>
                                    @endcan

                                    @can(\App\Enums\Permission::CampaignsDelete->value)
                                        <x-dropdown.separator />
                                        <x-dropdown.item
                                            icon="trash"
                                            variant="danger"
                                            wire:click="confirmDelete('{{ $campaign->uuid }}')"
                                            :disabled="! $campaign->canBeDeleted()"
                                            :title="$campaign->canBeDeleted() ? null : __('campaigns.delete.running')"
                                            class="disabled:cursor-not-allowed disabled:opacity-50"
                                            data-test="delete-campaign"
                                        >
                                            {{ __('campaigns.delete.button') }}
                                        </x-dropdown.item>
                                    @endcan
                                </x-dropdown>
                            @endif
                        </div>
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="8">{{ __('campaigns.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @if ($this->canSend)
        <x-modal.confirm
            name="start-campaign"
            action="startCampaign"
            variant="primary"
            :heading="__('campaigns.lifecycle.start_heading')"
            :confirm-label="__('campaigns.lifecycle.start_confirm')"
        >
            @if ($this->startSummary)
                <p class="font-medium text-neutral-900 dark:text-neutral-100">{{ $this->startSummary['name'] }}</p>
                <p class="mt-1">{{ __('campaigns.lifecycle.start_message.'.$this->startSummary['type'], ['count' => number_format($this->startSummary['subscribers'], 0, ',', ' ')]) }}</p>
            @endif
        </x-modal.confirm>
    @endif

    @if ($this->canSend)
        <x-modal name="schedule-campaign" :heading="__('campaigns.schedule.heading')">
            <div class="space-y-2">
                @if ($this->scheduleCandidate)
                    <p class="font-medium text-neutral-900 dark:text-neutral-100">{{ $this->scheduleCandidate->name }}</p>
                @endif

                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('campaigns.schedule.description', ['timezone' => \App\Models\Setting::timezone()]) }}</p>

                <x-input
                    type="datetime-local"
                    name="scheduledAt"
                    wire:model="scheduledAt"
                    :label="__('campaigns.schedule.start_time')"
                    :min="now()->setTimezone(\App\Models\Setting::timezone())->format('Y-m-d\TH:i')"
                    required
                />

                @error('scheduledAt')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror

                @can(\App\Enums\Permission::SettingsView->value)
                    <a href="{{ route('system-settings.edit') }}" wire:navigate class="text-xs font-medium text-accent-content hover:underline">{{ __('campaigns.schedule.change_timezone') }}</a>
                @endcan
            </div>

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                <x-button variant="primary" wire:click="scheduleCampaign" wire:loading.attr="disabled" wire:target="scheduleCampaign" data-test="schedule-confirm">
                    {{ __('campaigns.schedule.confirm') }}
                </x-button>
            </x-slot:footer>
        </x-modal>
    @endif

    @if ($this->canSend)
        <x-modal.confirm
            name="stop-campaign"
            action="stopCampaign"
            :heading="__('campaigns.lifecycle.stop_heading')"
            :confirm-label="__('campaigns.lifecycle.stop_confirm')"
        >
            @if ($this->stopSummary)
                {{ __('campaigns.lifecycle.stop_message', ['name' => $this->stopSummary['name'], 'count' => number_format($this->stopSummary['recipients'], 0, ',', ' ')]) }}
            @endif
        </x-modal.confirm>
    @endif

    @can(\App\Enums\Permission::CampaignsDelete->value)
        <x-modal.confirm
            name="delete-campaign"
            action="deleteCampaign"
            :heading="__('campaigns.delete.heading')"
            :confirm-label="__('campaigns.delete.confirm')"
        >
            @if ($summary = $this->deleteSummary)
                <p>{{ __('campaigns.delete.message', ['name' => $summary['name']]) }}</p>

                @if ($summary['sent'] > 0)
                    <div class="mt-3 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300" data-test="delete-stats-warning">
                        <x-icon.exclamation-triangle class="mt-0.5 size-4 shrink-0" />
                        <p>{{ __('campaigns.delete.stats_warning', [
                            'sent' => number_format($summary['sent'], 0, ',', ' '),
                            'opened' => number_format($summary['opened'], 0, ',', ' '),
                            'clicks' => number_format($summary['clicks'], 0, ',', ' '),
                        ]) }}</p>
                    </div>
                @endif
            @endif
        </x-modal.confirm>
    @endcan
</div>
