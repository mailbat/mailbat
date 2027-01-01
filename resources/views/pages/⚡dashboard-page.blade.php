<?php

use App\Actions\MeasureDeliverability;
use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\Subscriber;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    /**
     * The periods, in days, the figures (new subscribers, sends, rates) can cover, today included.
     *
     * @var list<int>
     */
    public const array PERIOD_OPTIONS = [7, 14, 21, 30, 60, 90];

    public const int DEFAULT_PERIOD = 30;

    /**
     * The chosen period in days. Kept in the URL, so it can be tampered with: read it through periodDays().
     */
    #[Url(except: self::DEFAULT_PERIOD)]
    public int $days = self::DEFAULT_PERIOD;

    public function mount(): void
    {
        Head::title(__('dashboard.meta.title'));
    }

    /**
     * The chosen period, or the default one when the chosen value is not one of the options.
     */
    #[Computed]
    public function periodDays(): int
    {
        return in_array($this->days, self::PERIOD_OPTIONS, true) ? $this->days : self::DEFAULT_PERIOD;
    }

    /**
     * The choices of the period select, days => label.
     *
     * @return array<int, string>
     */
    public function periodOptions(): array
    {
        return collect(self::PERIOD_OPTIONS)
            ->mapWithKeys(fn (int $days): array => [$days => __('dashboard.period.option', ['days' => $days])])
            ->all();
    }

    #[Computed]
    public function canViewSubscribers(): bool
    {
        return (bool) auth()->user()?->can(Permission::SubscribersView->value);
    }

    #[Computed]
    public function canViewCampaigns(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsView->value);
    }

    /**
     * The subscribers who receive mail, and how many of them signed up in the period.
     *
     * @return array{subscribed: int, new: int}
     */
    #[Computed]
    public function subscriberCounts(): array
    {
        $subscribed = Subscriber::query()->where('status', SubscriberStatus::Subscribed);

        return [
            'subscribed' => (clone $subscribed)->count(),
            'new' => $subscribed->where('created_at', '>=', $this->periodStart())->count(),
        ];
    }

    /**
     * The number of running and paused campaigns.
     *
     * @return array{active: int, paused: int}
     */
    #[Computed]
    public function campaignCounts(): array
    {
        $counts = Campaign::query()
            ->whereIn('status', [CampaignStatus::Active, CampaignStatus::Paused])
            ->groupBy('status')
            ->selectRaw('status, count(*) as aggregate')
            ->toBase()
            ->pluck('aggregate', 'status');

        return [
            'active' => (int) ($counts[CampaignStatus::Active->value] ?? 0),
            'paused' => (int) ($counts[CampaignStatus::Paused->value] ?? 0),
        ];
    }

    /**
     * The sent and failed deliveries of every campaign in the period, and how many of the sent ones were opened and clicked.
     *
     * @return array{sent: int, failed: int, opened: int, clicked: int}
     */
    #[Computed]
    public function deliveryCounts(): array
    {
        $counts = CampaignDelivery::query()
            ->where('sent_at', '>=', $this->periodStart())
            ->groupBy('status')
            ->selectRaw('status, count(*) as aggregate, sum(case when opened_at is null then 0 else 1 end) as opened, sum(case when clicked_at is null then 0 else 1 end) as clicked')
            ->toBase()
            ->get()
            ->keyBy('status');

        $sent = $counts[CampaignDeliveryStatus::Sent->value] ?? null;

        return [
            'sent' => (int) ($sent->aggregate ?? 0),
            'failed' => (int) ($counts[CampaignDeliveryStatus::Failed->value]->aggregate ?? 0),
            'opened' => (int) ($sent->opened ?? 0),
            'clicked' => (int) ($sent->clicked ?? 0),
        ];
    }

    /**
     * The emails of every campaign first opened and first clicked on each day of the period, oldest first. An email
     * counts once a day at most: on the day it was opened, and on the day a link of it was clicked, for the first time.
     *
     * @return list<array{date: CarbonInterface, opened: int, clicked: int}>
     */
    #[Computed]
    public function dailyEngagement(): array
    {
        $firstDay = $this->periodStart();

        $countPerDay = fn (string $column) => CampaignDelivery::query()
            ->where($column, '>=', $firstDay)
            ->groupBy(DB::raw("date({$column})"))
            ->selectRaw("date({$column}) as day, count(*) as aggregate")
            ->toBase()
            ->pluck('aggregate', 'day');

        $openedPerDay = $countPerDay('opened_at');
        $clickedPerDay = $countPerDay('clicked_at');

        $days = [];

        for ($offset = 0; $offset < $this->periodDays; $offset++) {
            $date = $firstDay->copy()->addDays($offset);

            $days[] = [
                'date' => $date,
                'opened' => (int) ($openedPerDay[$date->toDateString()] ?? 0),
                'clicked' => (int) ($clickedPerDay[$date->toDateString()] ?? 0),
            ];
        }

        return $days;
    }

    /**
     * The running and paused campaigns, the most recently started first, with their recipients in progress and their
     * sent, opened and clicked deliveries in the period.
     *
     * @return Collection<int, Campaign>
     */
    #[Computed]
    public function runningCampaigns(): Collection
    {
        $periodStart = $this->periodStart();
        $sent = fn (Builder $query) => $query->where('status', CampaignDeliveryStatus::Sent)->where('sent_at', '>=', $periodStart);

        return Campaign::query()
            ->whereIn('status', [CampaignStatus::Active, CampaignStatus::Paused])
            ->withCount([
                'recipients as recipients_in_progress_count' => fn (Builder $query) => $query->where('status', CampaignRecipientStatus::Active),
                'deliveries as sent_count' => $sent,
                'deliveries as opened_count' => fn (Builder $query) => $sent($query)->whereNotNull('opened_at'),
                'deliveries as clicked_count' => fn (Builder $query) => $sent($query)->whereNotNull('clicked_at'),
            ])
            ->latest('started_at')
            ->latest('id')
            ->get();
    }

    /**
     * The spam complaint and bounce rates of all the sending in the period (see MeasureDeliverability).
     *
     * @return array{sent: int, complaints: int, hard_bounces: int, soft_bounces: int, complaint_rate: float, bounce_rate: float, complaint_level: string, bounce_level: string}
     */
    #[Computed]
    public function deliverability(): array
    {
        return app(MeasureDeliverability::class)->since($this->periodStart());
    }

    /**
     * The running and paused campaigns whose complaint or bounce rate is over the limit.
     *
     * @return list<array{campaign: Campaign, rates: array{sent: int, complaints: int, hard_bounces: int, soft_bounces: int, complaint_rate: float, bounce_rate: float, complaint_level: string, bounce_level: string}}>
     */
    #[Computed]
    public function campaignsOverTheLimit(): array
    {
        return app(MeasureDeliverability::class)->overTheLimit($this->runningCampaigns);
    }

    /**
     * A part of a whole as a whole-number percentage, 0 when the whole is 0.
     */
    public function percentage(int $part, int $whole): int
    {
        return $whole === 0 ? 0 : (int) round($part / $whole * 100);
    }

    private function periodStart(): CarbonInterface
    {
        return today()->subDays($this->periodDays - 1);
    }
};
?>

<div class="flex flex-col gap-6" @if ($this->canViewCampaigns) wire:poll.60s @endif>
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('dashboard.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('dashboard.description', ['days' => $this->periodDays]) }}</p>
        </div>

        <div class="w-full sm:w-44">
            <x-select
                name="days"
                wire:model.live="days"
                :options="$this->periodOptions()"
                :aria-label="__('dashboard.period.label')"
            />
        </div>
    </div>

    @if ($this->canViewSubscribers || $this->canViewCampaigns)
        <div class="grid gap-4 transition-opacity sm:grid-cols-2 xl:grid-cols-4" wire:loading.class="opacity-60" wire:target="days">
            @if ($this->canViewSubscribers)
                <x-stat-card
                    data-test="stat-subscribers"
                    :label="__('dashboard.stats.subscribers')"
                    :value="$this->subscriberCounts['subscribed']"
                    icon="user-group"
                    :note="__('dashboard.stats.new_subscribers', ['count' => number_format($this->subscriberCounts['new'], 0, ',', ' '), 'days' => $this->periodDays])"
                    :href="route('subscribers.index')"
                />
            @endif

            @if ($this->canViewCampaigns)
                @php
                    $deliveries = $this->deliveryCounts;
                @endphp

                <x-stat-card
                    data-test="stat-running-campaigns"
                    :label="__('dashboard.stats.running_campaigns')"
                    :value="$this->campaignCounts['active']"
                    icon="paper-airplane"
                    :note="__('dashboard.stats.paused_campaigns', ['count' => $this->campaignCounts['paused']])"
                    :href="route('campaigns.index')"
                />
                <x-stat-card
                    data-test="stat-sent"
                    :label="__('dashboard.stats.sent', ['days' => $this->periodDays])"
                    :value="$deliveries['sent']"
                    icon="envelope"
                    :note="__('dashboard.stats.failed', ['count' => number_format($deliveries['failed'], 0, ',', ' '), 'rate' => $this->percentage($deliveries['failed'], $deliveries['sent'] + $deliveries['failed'])])"
                />
                <x-stat-card
                    data-test="stat-open-rate"
                    :label="__('dashboard.stats.open_rate', ['days' => $this->periodDays])"
                    :value="$this->percentage($deliveries['opened'], $deliveries['sent']).'%'"
                    icon="eye"
                    :note="__('dashboard.stats.click_rate', ['rate' => $this->percentage($deliveries['clicked'], $deliveries['sent'])])"
                />
            @endif
        </div>
    @endif

    @if ($this->canViewCampaigns)
        @php
            $engagementSeries = [
                'opened' => ['label' => __('dashboard.engagement.opened'), 'color' => 'text-[#257de0] dark:text-[#338ced]'],
                'clicked' => ['label' => __('dashboard.engagement.clicked'), 'color' => 'text-[#f47230] dark:text-[#e76624]'],
            ];

            $engagementPoints = array_map(fn (array $day): array => [
                'key' => $day['date']->toDateString(),
                'label' => $day['date']->translatedFormat(__('formats.chart_day')),
                'title' => $day['date']->translatedFormat(__('formats.day')),
                'values' => ['opened' => $day['opened'], 'clicked' => $day['clicked']],
            ], $this->dailyEngagement);
        @endphp

        <x-card icon="chart-bar" :heading="__('dashboard.engagement.heading')" :description="__('dashboard.engagement.description', ['days' => $this->periodDays])" data-test="engagement-chart" wire:loading.class="opacity-60" wire:target="days">
            <x-slot:actions>
                <x-chart.line.legend :series="$engagementSeries" />
            </x-slot:actions>

            <x-chart.line
                :label="__('dashboard.engagement.heading')"
                :series="$engagementSeries"
                :points="$engagementPoints"
                :empty="__('dashboard.engagement.empty')"
            />
        </x-card>

        @foreach ($this->campaignsOverTheLimit as $overTheLimit)
            <div wire:key="over-the-limit-{{ $overTheLimit['campaign']->id }}" class="flex items-start gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-500/20 dark:bg-red-500/10 dark:text-red-300" data-test="deliverability-warning">
                <x-icon.exclamation-triangle class="mt-0.5 size-5 shrink-0" />
                <p>
                    {{ __('dashboard.deliverability.campaign_warning', [
                        'campaign' => $overTheLimit['campaign']->name,
                        'complaint_rate' => MeasureDeliverability::format($overTheLimit['rates']['complaint_rate']),
                        'bounce_rate' => MeasureDeliverability::format($overTheLimit['rates']['bounce_rate']),
                    ]) }}
                    <a href="{{ route('campaigns.stats', $overTheLimit['campaign']) }}" wire:navigate class="font-medium underline">{{ __('dashboard.deliverability.view') }}</a>
                </p>
            </div>
        @endforeach

        <x-card icon="shield-check" :heading="__('dashboard.deliverability.heading')" :description="__('dashboard.deliverability.description', ['days' => $this->periodDays, 'limit' => MeasureDeliverability::format(MeasureDeliverability::COMPLAINT_LIMIT)])" data-test="deliverability" wire:loading.class="opacity-60" wire:target="days">
            <x-deliverability-rates :rates="$this->deliverability" />
        </x-card>

        <section class="flex flex-col gap-3" data-test="running-campaigns">
            <div class="flex items-center justify-between gap-4">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-neutral-900 dark:text-neutral-100">
                    <x-icon name="play" class="size-4 text-neutral-500 dark:text-neutral-400" />
                    {{ __('dashboard.running.heading') }}
                </h2>
                <a href="{{ route('campaigns.index') }}" wire:navigate class="inline-flex items-center gap-1 text-sm text-accent-content hover:underline">
                    {{ __('dashboard.running.all') }}
                    <x-icon.arrow-right class="size-4" />
                </a>
            </div>

            <x-table wire:loading.class="opacity-60" wire:target="days">
                <x-table.columns>
                    <x-table.column>{{ __('dashboard.running.columns.name') }}</x-table.column>
                    <x-table.column>{{ __('dashboard.running.columns.type') }}</x-table.column>
                    <x-table.column>{{ __('dashboard.running.columns.status') }}</x-table.column>
                    <x-table.column align="end">{{ __('dashboard.running.columns.in_progress') }}</x-table.column>
                    <x-table.column align="end">{{ __('dashboard.running.columns.sent') }}</x-table.column>
                    <x-table.column align="end">{{ __('dashboard.running.columns.opened') }}</x-table.column>
                    <x-table.column align="end">{{ __('dashboard.running.columns.clicked') }}</x-table.column>
                    <x-table.column>{{ __('dashboard.running.columns.started_at') }}</x-table.column>
                    <x-table.column align="end"><span class="sr-only">{{ __('dashboard.running.stats') }}</span></x-table.column>
                </x-table.columns>

                <x-table.rows>
                    @forelse ($this->runningCampaigns as $campaign)
                        <x-table.row :key="$campaign->id">
                            <x-table.cell variant="strong">
                                <a href="{{ route('campaigns.show', $campaign) }}" wire:navigate class="hover:text-accent-content hover:underline">{{ $campaign->name }}</a>
                            </x-table.cell>
                            <x-table.cell>
                                <span title="{{ $campaign->type->description() }}">{{ __('campaigns.types.'.$campaign->type->value.'.short') }}</span>
                            </x-table.cell>
                            <x-table.cell>
                                <x-badge :color="$campaign->status->color()">{{ $campaign->status->label() }}</x-badge>
                            </x-table.cell>
                            <x-table.cell align="end" class="tabular-nums">{{ number_format($campaign->recipients_in_progress_count, 0, ',', ' ') }}</x-table.cell>
                            <x-table.cell align="end" class="tabular-nums">{{ number_format($campaign->sent_count, 0, ',', ' ') }}</x-table.cell>
                            <x-table.cell align="end" class="tabular-nums">{{ $this->percentage($campaign->opened_count, $campaign->sent_count) }}%</x-table.cell>
                            <x-table.cell align="end" class="tabular-nums">{{ $this->percentage($campaign->clicked_count, $campaign->sent_count) }}%</x-table.cell>
                            <x-table.cell>{{ $campaign->started_at?->translatedFormat(__('formats.datetime')) ?? '–' }}</x-table.cell>
                            <x-table.cell align="end">
                                <x-button size="sm" variant="ghost" icon="chart-bar" :href="route('campaigns.stats', $campaign)" wire:navigate :aria-label="__('dashboard.running.stats')" />
                            </x-table.cell>
                        </x-table.row>
                    @empty
                        <x-table.empty colspan="9">{{ __('dashboard.running.empty') }}</x-table.empty>
                    @endforelse
                </x-table.rows>
            </x-table>
        </section>
    @endif
</div>
