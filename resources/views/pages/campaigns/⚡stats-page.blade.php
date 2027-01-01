<?php

use App\Actions\MeasureDeliverability;
use App\Actions\SummarizeCampaign;
use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The number of days the daily chart covers, today included.
     */
    public const int CHART_DAYS = 14;

    public Campaign $campaign;

    public function mount(Campaign $campaign): void
    {
        $this->campaign = $campaign;

        Head::title($campaign->name.' – '.__('campaigns.stats.meta.title'));
    }

    /**
     * The number of recipients in each status, and in all.
     *
     * @return array{total: int, active: int, completed: int, cancelled: int, stopped: int}
     */
    #[Computed]
    public function recipientCounts(): array
    {
        return app(SummarizeCampaign::class)->recipientCounts($this->campaign);
    }

    /**
     * The sent and failed deliveries, and how many of the sent ones were opened and clicked.
     *
     * @return array{sent: int, failed: int, opened: int, clicked: int}
     */
    #[Computed]
    public function deliveryCounts(): array
    {
        return app(SummarizeCampaign::class)->deliveryCounts($this->campaign);
    }

    /**
     * The links clicked most often: all their clicks, and the number of deliveries they were clicked in. The clicks of
     * machines are left out.
     *
     * @return list<array{url: string, clicks: int, recipients: int}>
     */
    #[Computed]
    public function topLinks(): array
    {
        return app(SummarizeCampaign::class)->topLinks($this->campaign);
    }

    /**
     * One row per email of the sequence (plus one for the deliveries of deleted emails, if any): how many recipients
     * wait for it, got it, opened it, clicked in it, or failed to get it.
     *
     * @return list<array{position: int|null, subject: string, waiting: int, sent: int, opened: int, clicked: int, failed: int, unsubscribed: int, bounced: int, complained: int}>
     */
    #[Computed]
    public function funnel(): array
    {
        return app(SummarizeCampaign::class)->funnel($this->campaign);
    }

    /**
     * The emails whose subject is A/B tested, each with how its variants did.
     *
     * @return list<array{email: CampaignEmail, position: int, results: list<array{variant: int, letter: string, subject: string, sent: int, opened: int, clicked: int}>}>
     */
    #[Computed]
    public function subjectTests(): array
    {
        $tests = [];

        foreach ($this->campaign->emails()->get() as $index => $email) {
            $email->setRelation('campaign', $this->campaign);

            if ($email->hasSubjectTest()) {
                $tests[] = ['email' => $email, 'position' => $index + 1, 'results' => $email->subjectTestResults()];
            }
        }

        return $tests;
    }

    /**
     * The sent and failed deliveries of each of the last CHART_DAYS days, oldest first.
     *
     * @return list<array{date: Carbon, sent: int, failed: int}>
     */
    #[Computed]
    public function daily(): array
    {
        $firstDay = today()->subDays(self::CHART_DAYS - 1);

        $counts = $this->campaign->deliveries()
            ->where('sent_at', '>=', $firstDay)
            ->groupBy(DB::raw('date(sent_at)'), 'status')
            ->selectRaw('date(sent_at) as day, status, count(*) as aggregate')
            ->toBase()
            ->get();

        $days = [];

        for ($offset = 0; $offset < self::CHART_DAYS; $offset++) {
            $date = $firstDay->copy()->addDays($offset);
            $dayCounts = $counts->where('day', $date->toDateString());

            $days[] = [
                'date' => $date,
                'sent' => (int) $dayCounts->where('status', CampaignDeliveryStatus::Sent->value)->sum('aggregate'),
                'failed' => (int) $dayCounts->where('status', CampaignDeliveryStatus::Failed->value)->sum('aggregate'),
            ];
        }

        return $days;
    }

    /**
     * The latest deliveries, newest first.
     *
     * @return Collection<int, CampaignDelivery>
     */
    #[Computed]
    public function recentDeliveries(): Collection
    {
        return $this->campaign->deliveries()
            ->with('recipient.subscriber')
            ->latest('sent_at')
            ->latest('id')
            ->limit(10)
            ->get();
    }

    /**
     * The unsubscriptions through the links of the campaign's emails, by the reason given (null: none given), the
     * reasons in their order and the most common one of no reason last.
     *
     * @return array{total: int, reasons: list<array{reason: \App\Enums\UnsubscribeReason|null, count: int}>}
     */
    #[Computed]
    public function unsubscriptions(): array
    {
        return app(SummarizeCampaign::class)->unsubscriptions($this->campaign);
    }

    /**
     * The spam complaint and bounce rates of the campaign (see MeasureDeliverability).
     *
     * @return array{sent: int, complaints: int, hard_bounces: int, soft_bounces: int, complaint_rate: float, bounce_rate: float, complaint_level: string, bounce_level: string}
     */
    #[Computed]
    public function deliverability(): array
    {
        return app(MeasureDeliverability::class)->forCampaign($this->campaign);
    }

    /**
     * The first openings and the clicks in each of the first hours after the sending (see SummarizeCampaign::hourly()).
     *
     * @return array{opens: list<int>, clicks: list<int>, later_opens: int, later_clicks: int}
     */
    #[Computed]
    public function hourly(): array
    {
        return app(SummarizeCampaign::class)->hourly($this->campaign);
    }

    /**
     * The campaign beside the previous campaigns of its type (see SummarizeCampaign::comparison()).
     *
     * @return array{current: array<string, mixed>, previous: list<array<string, mixed>>, average: array<string, float>|null}
     */
    #[Computed]
    public function comparison(): array
    {
        return app(SummarizeCampaign::class)->comparison($this->campaign);
    }

    /**
     * The opens and clicks taken for machines' (see DetectMachineTraffic), left out of the figures.
     *
     * @return array{opens: int, clicks: int}
     */
    #[Computed]
    public function machineTraffic(): array
    {
        return app(SummarizeCampaign::class)->machineTraffic($this->campaign);
    }

    /**
     * A part of a whole as a whole-number percentage, 0 when the whole is 0.
     */
    public function percentage(int $part, int $whole): int
    {
        return $whole === 0 ? 0 : (int) round($part / $whole * 100);
    }
};
?>

<div class="flex flex-col gap-6" @if ($campaign->status === \App\Enums\CampaignStatus::Active) wire:poll.30s @endif>
    <div>
        <a href="{{ route('campaigns.show', $campaign) }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('campaigns.stats.back') }}
        </a>

        <div class="mt-4 flex flex-wrap items-center gap-2">
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ $campaign->name }}</h1>
            <x-badge :color="$campaign->status->color()">{{ $campaign->status->label() }}</x-badge>
        </div>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            {{ __('campaigns.stats.heading') }}
            @if ($campaign->started_at)
                · {{ __('campaigns.lifecycle.started_at', ['date' => $campaign->started_at->translatedFormat(__('formats.datetime'))]) }}
            @endif
        </p>
    </div>

    @if ($campaign->status === \App\Enums\CampaignStatus::Draft)
        <x-card>
            <p class="py-6 text-center text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.stats.not_started') }}</p>
        </x-card>
    @else
        @php
            $recipients = $this->recipientCounts;
            $deliveries = $this->deliveryCounts;
            $attempted = $deliveries['sent'] + $deliveries['failed'];
        @endphp

        @unless ($campaign->tracksOpensNow())
            <div class="flex items-start gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-300" data-test="open-tracking-off">
                <x-icon.eye-slash class="mt-0.5 size-5 shrink-0" />
                <p>{{ __('campaigns.stats.open_tracking_off') }}</p>
            </div>
        @endunless

        {{-- Key figures --}}
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6">
            @foreach ([
                ['label' => __('campaigns.stats.recipients'), 'value' => $recipients['total'], 'icon' => 'user-group', 'note' => null],
                ['label' => __('campaigns.stats.in_progress'), 'value' => $recipients['active'], 'icon' => 'clock', 'note' => __('campaigns.stats.cancelled').': '.number_format($recipients['cancelled'], 0, ',', ' ').($recipients['stopped'] > 0 ? ' · '.__('campaigns.stats.stopped').': '.number_format($recipients['stopped'], 0, ',', ' ') : '')],
                ['label' => __('campaigns.stats.sent'), 'value' => $deliveries['sent'], 'icon' => 'paper-airplane', 'note' => __('campaigns.stats.failure_rate', ['rate' => $this->percentage($deliveries['failed'], $attempted)])],
                ['label' => __('campaigns.stats.opened'), 'value' => $deliveries['opened'], 'icon' => 'eye', 'note' => __('campaigns.stats.open_rate', ['rate' => $this->percentage($deliveries['opened'], $deliveries['sent'])])],
                ['label' => __('campaigns.stats.clicked'), 'value' => $deliveries['clicked'], 'icon' => 'cursor-arrow-rays', 'note' => __('campaigns.stats.click_rate', ['rate' => $this->percentage($deliveries['clicked'], $deliveries['sent'])])],
                ['label' => __('campaigns.stats.completed'), 'value' => $recipients['completed'], 'icon' => 'flag', 'note' => __('campaigns.stats.completion_rate', ['rate' => $this->percentage($recipients['completed'], $recipients['total'])])],
            ] as $figure)
                <x-stat-card wire:key="figure-{{ $loop->index }}" :label="$figure['label']" :value="$figure['value']" :icon="$figure['icon']" :note="$figure['note']" />
            @endforeach
        </div>

        @php
            $machineTraffic = $this->machineTraffic;
        @endphp
        @if ($machineTraffic['opens'] + $machineTraffic['clicks'] > 0)
            <p class="-mt-2 flex items-start gap-2 text-sm text-neutral-500 dark:text-neutral-400" data-test="machine-traffic">
                <x-icon.information-circle class="mt-0.5 size-4 shrink-0" />
                {{ __('campaigns.machine_traffic.left_out', ['opens' => number_format($machineTraffic['opens'], 0, ',', ' '), 'clicks' => number_format($machineTraffic['clicks'], 0, ',', ' ')]) }}
            </p>
        @endif

        {{-- Complaints and bounces --}}
        @php
            $deliverability = $this->deliverability;
        @endphp
        @if ($deliverability['complaint_level'] === 'danger' || $deliverability['bounce_level'] === 'danger')
            <div class="flex items-start gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-500/20 dark:bg-red-500/10 dark:text-red-300" data-test="deliverability-warning">
                <x-icon.exclamation-triangle class="mt-0.5 size-5 shrink-0" />
                <p>{{ $deliverability['complaint_level'] === 'danger' ? __('campaigns.deliverability.complaint_warning', ['rate' => MeasureDeliverability::format($deliverability['complaint_rate']), 'limit' => MeasureDeliverability::format(MeasureDeliverability::COMPLAINT_LIMIT)]) : __('campaigns.deliverability.bounce_warning', ['rate' => MeasureDeliverability::format($deliverability['bounce_rate']), 'limit' => MeasureDeliverability::format(MeasureDeliverability::BOUNCE_LIMIT)]) }}</p>
            </div>
        @endif

        <x-card icon="shield-check" :heading="__('campaigns.deliverability.heading')" :description="__('campaigns.deliverability.description', ['target' => MeasureDeliverability::format(MeasureDeliverability::COMPLAINT_TARGET), 'limit' => MeasureDeliverability::format(MeasureDeliverability::COMPLAINT_LIMIT)])" data-test="deliverability">
            <x-deliverability-rates :rates="$deliverability" />
        </x-card>

        {{-- Where the recipients are --}}
        <x-card icon="queue-list" :heading="__('campaigns.stats.funnel')" :description="__('campaigns.stats.funnel_description')" flush>
            <div class="overflow-x-auto">
                <table class="w-full text-start text-sm">
                    <thead class="text-xs text-neutral-500 dark:text-neutral-400">
                        <tr class="border-b border-neutral-200 dark:border-neutral-800">
                            <th class="px-5 py-3 text-start font-medium">{{ __('campaigns.stats.columns.email') }}</th>
                            <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.waiting') }}</th>
                            <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.sent') }}</th>
                            <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.opened') }}</th>
                            <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.clicked') }}</th>
                            <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.failed') }}</th>
                            <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.unsubscribed') }}</th>
                            <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.bounced') }}</th>
                            <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.complained') }}</th>
                            <th class="w-1/4 px-5 py-3 text-start font-medium">{{ __('campaigns.stats.columns.reach') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                        @foreach ($this->funnel as $row)
                            @php
                                $reach = $this->percentage($row['sent'], $recipients['total']);
                            @endphp
                            <tr wire:key="funnel-{{ $row['position'] ?? 'deleted' }}">
                                <td class="px-5 py-3">
                                    <div class="flex items-center gap-3">
                                        <span @class([
                                            'flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold',
                                            'border border-accent/30 text-accent-content' => $row['position'] !== null,
                                            'bg-neutral-100 text-neutral-400 dark:bg-neutral-800' => $row['position'] === null,
                                        ])>{{ $row['position'] ?? '–' }}</span>
                                        <span @class(['font-medium text-neutral-900 dark:text-neutral-100', 'italic text-neutral-500!' => $row['position'] === null])>{{ $row['subject'] }}</span>
                                    </div>
                                </td>
                                <td class="px-5 py-3 text-end tabular-nums">
                                    <span @class(['font-semibold text-accent-content' => $row['waiting'] > 0, 'text-neutral-400' => $row['waiting'] === 0])>{{ number_format($row['waiting'], 0, ',', ' ') }}</span>
                                </td>
                                <td class="px-5 py-3 text-end tabular-nums text-neutral-900 dark:text-neutral-100">{{ number_format($row['sent'], 0, ',', ' ') }}</td>
                                <td class="px-5 py-3 text-end tabular-nums whitespace-nowrap">
                                    <span class="text-neutral-900 dark:text-neutral-100">{{ number_format($row['opened'], 0, ',', ' ') }}</span>
                                    <span class="ms-1 text-xs text-neutral-500 dark:text-neutral-400">({{ $this->percentage($row['opened'], $row['sent']) }}%)</span>
                                </td>
                                <td class="px-5 py-3 text-end tabular-nums whitespace-nowrap">
                                    <span class="text-neutral-900 dark:text-neutral-100">{{ number_format($row['clicked'], 0, ',', ' ') }}</span>
                                    <span class="ms-1 text-xs text-neutral-500 dark:text-neutral-400">({{ $this->percentage($row['clicked'], $row['sent']) }}%)</span>
                                </td>
                                <td class="px-5 py-3 text-end tabular-nums">
                                    <span @class(['text-red-600 dark:text-red-400' => $row['failed'] > 0, 'text-neutral-400' => $row['failed'] === 0])>{{ number_format($row['failed'], 0, ',', ' ') }}</span>
                                </td>
                                @foreach (['unsubscribed', 'bounced', 'complained'] as $lossColumn)
                                    <td class="px-5 py-3 text-end tabular-nums whitespace-nowrap" data-test="funnel-{{ $lossColumn }}">
                                        @if ($row[$lossColumn] > 0)
                                            <span class="text-neutral-900 dark:text-neutral-100">{{ number_format($row[$lossColumn], 0, ',', ' ') }}</span>
                                            <span class="ms-1 text-xs text-neutral-500 dark:text-neutral-400">({{ \App\Actions\MeasureDeliverability::format($row['sent'] === 0 ? 0.0 : round($row[$lossColumn] / $row['sent'] * 100, 2)) }})</span>
                                        @else
                                            <span class="text-neutral-400">0</span>
                                        @endif
                                    </td>
                                @endforeach
                                <td class="px-5 py-3">
                                    <div class="flex items-center gap-3">
                                        <div class="h-2 flex-1 overflow-hidden rounded-full bg-neutral-100 dark:bg-neutral-800">
                                            <div class="h-full rounded-full bg-accent" style="width: {{ $reach }}%"></div>
                                        </div>
                                        <span class="w-10 text-end text-xs tabular-nums text-neutral-500 dark:text-neutral-400">{{ $reach }}%</span>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-card>

        {{-- A/B tests of the subjects --}}
        @foreach ($this->subjectTests as $test)
            @php
                $testEmail = $test['email'];
                $metric = $testEmail->picksSubjectWinner() ? ($testEmail->subject_test_metric ?? \App\Enums\SubjectTestMetric::Opens) : null;
                $winnerDueAt = $testEmail->awaitsSubjectWinner() ? $testEmail->subjectWinnerDueAt() : null;
            @endphp
            <x-card wire:key="subject-test-{{ $testEmail->id }}" icon="chart-bar" :heading="__('campaigns.subject_test.stats_heading', ['position' => $test['position']])" :description="$metric ? __('campaigns.subject_test.stats_winner_description', ['percentage' => $testEmail->subject_test_percentage, 'hours' => $testEmail->subject_test_hours, 'metric' => mb_strtolower($metric->label())]) : __('campaigns.subject_test.stats_split_description')" flush data-test="subject-test-results">
                @if ($winnerDueAt)
                    <x-slot:actions>
                        <x-badge color="amber">{{ __('campaigns.subject_test.winner_due', ['date' => $winnerDueAt->translatedFormat(__('formats.datetime'))]) }}</x-badge>
                    </x-slot:actions>
                @endif
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-neutral-500 dark:text-neutral-400">
                            <tr class="border-b border-neutral-200 dark:border-neutral-800">
                                <th class="px-5 py-3 text-start font-medium">{{ __('campaigns.subject_test.columns.subject') }}</th>
                                <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.sent') }}</th>
                                <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.opened') }}</th>
                                <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.clicked') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                            @foreach ($test['results'] as $result)
                                <tr wire:key="subject-test-{{ $testEmail->id }}-{{ $result['variant'] }}">
                                    <td class="px-5 py-3">
                                        <div class="flex items-center gap-3">
                                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full border border-accent/30 text-xs font-semibold text-accent-content">{{ $result['letter'] }}</span>
                                            <span class="font-medium text-neutral-900 dark:text-neutral-100">{{ $result['subject'] }}</span>
                                            @if ($testEmail->winning_subject_variant === $result['variant'])
                                                <x-badge color="green" data-test="subject-test-winner">{{ __('campaigns.subject_test.winner') }}</x-badge>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-5 py-3 text-end tabular-nums text-neutral-900 dark:text-neutral-100">{{ number_format($result['sent'], 0, ',', ' ') }}</td>
                                    <td class="px-5 py-3 text-end tabular-nums whitespace-nowrap">
                                        <span class="text-neutral-900 dark:text-neutral-100">{{ number_format($result['opened'], 0, ',', ' ') }}</span>
                                        <span class="ms-1 text-xs text-neutral-500 dark:text-neutral-400">({{ $this->percentage($result['opened'], $result['sent']) }}%)</span>
                                    </td>
                                    <td class="px-5 py-3 text-end tabular-nums whitespace-nowrap">
                                        <span class="text-neutral-900 dark:text-neutral-100">{{ number_format($result['clicked'], 0, ',', ' ') }}</span>
                                        <span class="ms-1 text-xs text-neutral-500 dark:text-neutral-400">({{ $this->percentage($result['clicked'], $result['sent']) }}%)</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-card>
        @endforeach

        {{-- When the recipients opened and clicked --}}
        @php
            $hourly = $this->hourly;
            $hourlyCharts = [
                'opens' => ['label' => __('campaigns.stats.hourly.opens'), 'color' => 'bg-accent', 'later' => $hourly['later_opens']],
                'clicks' => ['label' => __('campaigns.stats.hourly.clicks'), 'color' => 'bg-sky-500', 'later' => $hourly['later_clicks']],
            ];
        @endphp
        <x-card icon="clock" :heading="__('campaigns.stats.hourly.heading')" :description="__('campaigns.stats.hourly.description', ['hours' => \App\Actions\SummarizeCampaign::HOURLY_HOURS])" data-test="hourly">
            <div class="flex flex-col gap-6">
                @foreach ($hourlyCharts as $seriesKey => $chart)
                    <div wire:key="hourly-{{ $seriesKey }}" data-test="hourly-{{ $seriesKey }}">
                        <div class="mb-2 flex items-baseline justify-between gap-4">
                            <h3 class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ $chart['label'] }}</h3>
                            @if ($chart['later'] > 0)
                                <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.stats.hourly.later', ['count' => number_format($chart['later'], 0, ',', ' '), 'hours' => \App\Actions\SummarizeCampaign::HOURLY_HOURS]) }}</p>
                            @endif
                        </div>
                        <x-chart.bar
                            height="h-32"
                            :label="$chart['label']"
                            :series="[$seriesKey => ['label' => $chart['label'], 'color' => $chart['color']]]"
                            :bars="array_map(fn (int $count, int $hour): array => [
                                'key' => $seriesKey.'-'.$hour,
                                'label' => $hour % 6 === 0 ? __('campaigns.stats.hourly.hour', ['hour' => $hour]) : '',
                                'title' => __('campaigns.stats.hourly.bar_title', ['from' => $hour, 'to' => $hour + 1, 'count' => $count, 'label' => mb_strtolower($chart['label'])]),
                                'values' => [$seriesKey => $count],
                            ], $hourly[$seriesKey], array_keys($hourly[$seriesKey]))"
                            :empty="__('campaigns.stats.hourly.empty')"
                        />
                    </div>
                @endforeach
            </div>
        </x-card>

        {{-- Compared with the previous campaigns --}}
        @php
            $comparison = $this->comparison;
            $comparedRates = [
                'open_rate' => ['label' => __('campaigns.stats.comparison.open_rate'), 'higherIsBetter' => true],
                'click_rate' => ['label' => __('campaigns.stats.comparison.click_rate'), 'higherIsBetter' => true],
                'unsubscribe_rate' => ['label' => __('campaigns.stats.comparison.unsubscribe_rate'), 'higherIsBetter' => false],
                'bounce_rate' => ['label' => __('campaigns.stats.comparison.bounce_rate'), 'higherIsBetter' => false],
                'complaint_rate' => ['label' => __('campaigns.stats.comparison.complaint_rate'), 'higherIsBetter' => false],
            ];
        @endphp
        <x-card icon="chart-bar" :heading="__('campaigns.stats.comparison.heading')" :description="__('campaigns.stats.comparison.description', ['count' => \App\Actions\SummarizeCampaign::PREVIOUS_CAMPAIGNS, 'type' => __('campaigns.types.'.$campaign->type->value.'.short')])" flush data-test="comparison">
            @if ($comparison['previous'] === [])
                <p class="px-5 py-8 text-center text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.stats.comparison.empty') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-neutral-500 dark:text-neutral-400">
                            <tr class="border-b border-neutral-200 dark:border-neutral-800">
                                <th class="px-5 py-3 text-start font-medium">{{ __('campaigns.stats.comparison.campaign') }}</th>
                                <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.columns.sent') }}</th>
                                @foreach ($comparedRates as $rateKey => $rate)
                                    <th class="px-5 py-3 text-end font-medium">{{ $rate['label'] }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                            <tr class="bg-accent/5" data-test="comparison-current">
                                <td class="px-5 py-3 font-medium text-neutral-900 dark:text-neutral-100">{{ __('campaigns.stats.comparison.this_campaign') }}</td>
                                <td class="px-5 py-3 text-end tabular-nums text-neutral-900 dark:text-neutral-100">{{ number_format($comparison['current']['sent'], 0, ',', ' ') }}</td>
                                @foreach ($comparedRates as $rateKey => $rate)
                                    @php
                                        $difference = is_null($comparison['average']) ? null : round($comparison['current'][$rateKey] - $comparison['average'][$rateKey], 2);
                                        $isBetter = $difference !== null && $difference != 0.0 && (($difference > 0) === $rate['higherIsBetter']);
                                    @endphp
                                    <td class="px-5 py-3 text-end tabular-nums whitespace-nowrap">
                                        <span class="font-medium text-neutral-900 dark:text-neutral-100">{{ MeasureDeliverability::format($comparison['current'][$rateKey]) }}</span>
                                        @if ($difference !== null && $difference != 0.0 && $comparison['current']['sent'] > 0)
                                            <span @class(['ms-1 block text-xs', 'text-green-600 dark:text-green-400' => $isBetter, 'text-red-600 dark:text-red-400' => ! $isBetter]) data-test="comparison-difference-{{ $rateKey }}">
                                                {{ __('campaigns.stats.comparison.difference', ['difference' => ($difference > 0 ? '+' : '−').number_format(abs($difference), 2, ',', ' ')]) }}
                                            </span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                            @if ($comparison['average'])
                                <tr data-test="comparison-average">
                                    <td class="px-5 py-3 text-neutral-500 italic dark:text-neutral-400">{{ __('campaigns.stats.comparison.average', ['count' => count($comparison['previous'])]) }}</td>
                                    <td class="px-5 py-3"></td>
                                    @foreach ($comparedRates as $rateKey => $rate)
                                        <td class="px-5 py-3 text-end tabular-nums text-neutral-600 dark:text-neutral-300">{{ MeasureDeliverability::format($comparison['average'][$rateKey]) }}</td>
                                    @endforeach
                                </tr>
                            @endif
                            @foreach ($comparison['previous'] as $previous)
                                <tr wire:key="comparison-{{ $previous['campaign']->id }}">
                                    <td class="px-5 py-3">
                                        <a href="{{ route('campaigns.stats', $previous['campaign']) }}" wire:navigate class="text-accent-content hover:underline">{{ $previous['campaign']->name }}</a>
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ $previous['campaign']->started_at?->translatedFormat(__('formats.date')) }}</span>
                                    </td>
                                    <td class="px-5 py-3 text-end tabular-nums text-neutral-900 dark:text-neutral-100">{{ number_format($previous['sent'], 0, ',', ' ') }}</td>
                                    @foreach ($comparedRates as $rateKey => $rate)
                                        <td class="px-5 py-3 text-end tabular-nums text-neutral-600 dark:text-neutral-300">{{ MeasureDeliverability::format($previous[$rateKey]) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>

        {{-- Why the recipients unsubscribed --}}
        @php
            $unsubscriptions = $this->unsubscriptions;
        @endphp
        <x-card icon="user-minus" :heading="__('campaigns.stats.unsubscriptions')" :description="trans_choice('campaigns.stats.unsubscriptions_description', $unsubscriptions['total'], ['count' => number_format($unsubscriptions['total'], 0, ',', ' ')])" flush data-test="unsubscriptions">
            @if ($unsubscriptions['total'] === 0)
                <p class="px-5 py-8 text-center text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.stats.unsubscriptions_empty') }}</p>
            @else
                <ul class="divide-y divide-neutral-200 dark:divide-neutral-800">
                    @foreach ($unsubscriptions['reasons'] as $row)
                        <li wire:key="unsubscription-reason-{{ $row['reason']?->value ?? 'none' }}" class="flex items-center gap-4 px-5 py-3 text-sm">
                            <span class="min-w-0 flex-1 {{ $row['reason'] ? 'text-neutral-900 dark:text-neutral-100' : 'text-neutral-500 dark:text-neutral-400' }}">{{ $row['reason']?->label() ?? __('subscriptions.unsubscribe.no_reason') }}</span>
                            <span class="w-24 shrink-0">
                                <span class="block h-1.5 rounded-full bg-neutral-100 dark:bg-neutral-800">
                                    <span class="block h-1.5 rounded-full bg-accent" style="width: {{ $this->percentage($row['count'], $unsubscriptions['total']) }}%"></span>
                                </span>
                            </span>
                            <span class="w-20 shrink-0 text-end tabular-nums text-neutral-900 dark:text-neutral-100">{{ number_format($row['count'], 0, ',', ' ') }} <span class="text-neutral-500 dark:text-neutral-400">({{ $this->percentage($row['count'], $unsubscriptions['total']) }}%)</span></span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        {{-- Most clicked links --}}
        <x-card icon="cursor-arrow-rays" :heading="__('campaigns.stats.links')" :description="__('campaigns.stats.links_description')" flush>
            @if ($this->topLinks === [])
                <p class="px-5 py-8 text-center text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.stats.links_empty') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-neutral-500 dark:text-neutral-400">
                            <tr class="border-b border-neutral-200 dark:border-neutral-800">
                                <th class="px-5 py-3 text-start font-medium">{{ __('campaigns.stats.links_columns.url') }}</th>
                                <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.links_columns.clicks') }}</th>
                                <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.links_columns.recipients') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                            @foreach ($this->topLinks as $link)
                                <tr wire:key="link-{{ $loop->index }}">
                                    <td class="max-w-md truncate px-5 py-3">
                                        <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" class="text-accent-content hover:underline" title="{{ $link['url'] }}">{{ $link['url'] }}</a>
                                    </td>
                                    <td class="px-5 py-3 text-end tabular-nums text-neutral-900 dark:text-neutral-100">{{ number_format($link['clicks'], 0, ',', ' ') }}</td>
                                    <td class="px-5 py-3 text-end tabular-nums text-neutral-900 dark:text-neutral-100">{{ number_format($link['recipients'], 0, ',', ' ') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>

        {{-- Sends per day --}}
        @php
            $dailySeries = [
                'sent' => ['label' => __('campaigns.stats.legend_sent'), 'color' => 'bg-accent'],
                'failed' => ['label' => __('campaigns.stats.legend_failed'), 'color' => 'bg-red-500'],
            ];

            $dailyBars = array_map(fn (array $day): array => [
                'key' => $day['date']->toDateString(),
                'label' => $day['date']->translatedFormat(__('formats.chart_day')),
                'title' => $day['date']->translatedFormat(__('formats.month_day')).': '.__('campaigns.stats.legend_sent').' '.$day['sent'].', '.__('campaigns.stats.legend_failed').' '.$day['failed'],
                'values' => ['sent' => $day['sent'], 'failed' => $day['failed']],
            ], $this->daily);
        @endphp

        <x-card icon="chart-bar" :heading="__('campaigns.stats.daily')" :description="__('campaigns.stats.daily_description', ['days' => $this::CHART_DAYS])">
            <x-slot:actions>
                <x-chart.bar.legend :series="$dailySeries" />
            </x-slot:actions>

            <x-chart.bar
                :label="__('campaigns.stats.daily')"
                :series="$dailySeries"
                :bars="$dailyBars"
                :empty="__('campaigns.stats.daily_empty')"
            />
        </x-card>

        {{-- Latest deliveries --}}
        <x-card icon="paper-airplane" :heading="__('campaigns.stats.recent')" flush>
            @if ($this->recentDeliveries->isEmpty())
                <p class="px-5 py-8 text-center text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.stats.recent_empty') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-neutral-500 dark:text-neutral-400">
                            <tr class="border-b border-neutral-200 dark:border-neutral-800">
                                <th class="px-5 py-3 text-start font-medium">{{ __('campaigns.stats.recent_columns.subscriber') }}</th>
                                <th class="px-5 py-3 text-start font-medium">{{ __('campaigns.stats.recent_columns.email') }}</th>
                                <th class="px-5 py-3 text-start font-medium">{{ __('campaigns.stats.recent_columns.status') }}</th>
                                <th class="px-5 py-3 text-start font-medium">{{ __('campaigns.stats.recent_columns.opened_at') }}</th>
                                <th class="px-5 py-3 text-end font-medium">{{ __('campaigns.stats.recent_columns.sent_at') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                            @foreach ($this->recentDeliveries as $delivery)
                                <tr wire:key="delivery-{{ $delivery->id }}">
                                    <td class="px-5 py-3 text-neutral-900 dark:text-neutral-100">{{ $delivery->recipient?->subscriber?->email }}</td>
                                    <td class="max-w-xs truncate px-5 py-3 text-neutral-600 dark:text-neutral-300">{{ $delivery->subject }}</td>
                                    <td class="px-5 py-3">
                                        <x-badge :color="match ($delivery->status) { \App\Enums\CampaignDeliveryStatus::Sent => 'green', \App\Enums\CampaignDeliveryStatus::Sending => 'neutral', \App\Enums\CampaignDeliveryStatus::Failed => 'red' }" :title="$delivery->error">{{ $delivery->status->label() }}</x-badge>
                                    </td>
                                    <td class="px-5 py-3 whitespace-nowrap">
                                        @if ($delivery->wasOpened())
                                            <span class="inline-flex items-center gap-1.5 text-neutral-700 dark:text-neutral-300" title="{{ __('campaigns.stats.open_count', ['count' => $delivery->open_count]) }}">
                                                <x-icon.eye class="size-4 text-accent-content" />
                                                {{ $delivery->opened_at->translatedFormat(__('formats.datetime')) }}
                                            </span>
                                            @if ($delivery->wasClicked())
                                                <span class="ms-2 inline-flex items-center gap-1 text-xs text-neutral-500 dark:text-neutral-400" title="{{ __('campaigns.stats.click_count', ['count' => $delivery->click_count]) }}" data-test="delivery-clicked">
                                                    <x-icon.cursor-arrow-rays class="size-4 text-accent-content" />
                                                    {{ $delivery->click_count }}
                                                </span>
                                            @endif
                                        @else
                                            <span class="text-neutral-400">–</span>
                                        @endif
                                    </td>
                                    <td class="px-5 py-3 text-end whitespace-nowrap text-neutral-500 dark:text-neutral-400">{{ $delivery->sent_at->translatedFormat(__('formats.datetime')) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif
</div>
