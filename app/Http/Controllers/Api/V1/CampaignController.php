<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\MeasureDeliverability;
use App\Actions\SummarizeCampaign;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\EmailFormat;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CampaignResource;
use App\Models\Campaign;
use App\Models\EmailTemplate;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\Sender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The campaigns through the API: list and read them, create a draft with its emails, start (or schedule), pause,
 * resume and stop it, and read its statistics. A call that does not fit the status of the campaign (e.g. pausing a
 * draft) answers 409.
 */
class CampaignController extends Controller
{
    /**
     * The most emails a campaign can be created with in one call.
     */
    public const int MAX_EMAILS = 50;

    /**
     * The longest wait before an email, as in the sequence editor.
     */
    public const int MAX_DELAY_VALUE = 9999;

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(CampaignStatus::class)],
            'type' => ['sometimes', Rule::enum(CampaignType::class)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $campaigns = Campaign::query()
            ->with(['mailingLists', 'segment', 'sender'])
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['type']), fn ($query) => $query->where('type', $filters['type']))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 50);

        return CampaignResource::collection($campaigns);
    }

    public function show(Campaign $campaign): CampaignResource
    {
        return $this->resource($campaign);
    }

    /**
     * Create a draft campaign, with the emails of its sequence in their order. An email is written in the call
     * (Markdown, HTML or plain text) or taken from a template of the library; a drag and drop email needs a template.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(CampaignType::class)],
            'lists' => ['sometimes', 'array', 'max:50'],
            'lists.*' => ['required', 'uuid', Rule::exists('mailing_lists', 'uuid')->where('is_archived', false)],
            'segment' => ['sometimes', 'nullable', 'uuid', Rule::exists('segments', 'uuid')],
            'sender' => ['sometimes', 'nullable', 'uuid', Rule::exists('senders', 'uuid')],
            'rotates_senders' => ['sometimes', 'boolean'],
            'tracks_opens' => ['sometimes', 'boolean'],
            'emails' => ['sometimes', 'array', 'max:'.self::MAX_EMAILS],
            'emails.*' => ['array:template,subject,format,body,delay_value,delay_unit'],
            'emails.*.template' => ['nullable', 'uuid', Rule::exists('email_templates', 'uuid')],
            'emails.*.subject' => ['nullable', 'string', 'max:255'],
            'emails.*.format' => ['nullable', Rule::in([EmailFormat::Markdown->value, EmailFormat::Html->value, EmailFormat::Text->value])],
            'emails.*.body' => ['nullable', 'string', 'max:1000000'],
            'emails.*.delay_value' => ['sometimes', 'integer', 'min:0', 'max:'.self::MAX_DELAY_VALUE],
            'emails.*.delay_unit' => ['sometimes', Rule::enum(DelayUnit::class)],
        ]);

        $emails = $this->emailsToCreate($data['emails'] ?? []);

        $campaign = DB::transaction(function () use ($data, $emails): Campaign {
            $campaign = Campaign::query()->create([
                'name' => trim($data['name']),
                'type' => $data['type'],
                'segment_id' => isset($data['segment']) ? Segment::query()->where('uuid', $data['segment'])->value('id') : null,
                'sender_id' => isset($data['sender']) ? Sender::query()->where('uuid', $data['sender'])->value('id') : null,
                'rotates_senders' => (bool) ($data['rotates_senders'] ?? false),
                'tracks_opens' => (bool) ($data['tracks_opens'] ?? true),
                'status' => CampaignStatus::Draft,
            ]);

            $campaign->mailingLists()->attach(MailingList::query()->whereIn('uuid', $data['lists'] ?? [])->pluck('id'));

            foreach ($emails as $index => $email) {
                $campaign->emails()->create([...$email, 'position' => $index + 1]);
            }

            return $campaign;
        });

        return $this->resource($campaign)->response()->setStatusCode(201);
    }

    /**
     * Start the draft now, or at "scheduled_at" (a broadcast only). It needs lists and emails with content.
     */
    public function start(Request $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validate([
            'scheduled_at' => ['sometimes', 'nullable', 'date', 'after:'.now()->addMinute()->toIso8601String()],
        ]);

        abort_unless($campaign->status === CampaignStatus::Draft, 409, __('api.campaigns.not_draft'));

        if (! $campaign->canBeStarted()) {
            throw ValidationException::withMessages(['campaign' => __('campaigns.lifecycle.start_requirements')]);
        }

        if (isset($data['scheduled_at'])) {
            if (! $campaign->canBeScheduled()) {
                throw ValidationException::withMessages(['scheduled_at' => __('api.campaigns.not_schedulable')]);
            }

            $campaign->schedule(Carbon::parse($data['scheduled_at']));

            return $this->resource($campaign)->response();
        }

        $enrolledCount = $campaign->start();

        return $this->resource($campaign)->additional(['meta' => ['subscribers_count' => $enrolledCount]])->response();
    }

    public function pause(Campaign $campaign): CampaignResource
    {
        abort_unless($campaign->status === CampaignStatus::Active, 409, __('api.campaigns.not_active'));

        $campaign->pause();

        return $this->resource($campaign);
    }

    public function resume(Campaign $campaign): CampaignResource
    {
        abort_unless($campaign->status === CampaignStatus::Paused, 409, __('api.campaigns.not_paused'));

        $campaign->resume();

        return $this->resource($campaign);
    }

    /**
     * End a running or paused campaign: nothing more is sent.
     */
    public function stop(Campaign $campaign): CampaignResource
    {
        abort_unless($campaign->status->canBeStopped(), 409, __('api.campaigns.not_stoppable'));

        $campaign->stop();

        return $this->resource($campaign);
    }

    /**
     * The figures of the statistics page: the opens and clicks of people (see DetectMachineTraffic), the complaint
     * and bounce rates (see MeasureDeliverability), the unsubscriptions, the most clicked links and each email.
     */
    public function stats(Campaign $campaign, SummarizeCampaign $summary, MeasureDeliverability $measureDeliverability): JsonResponse
    {
        $deliveries = $summary->deliveryCounts($campaign);
        $unsubscriptions = $summary->unsubscriptions($campaign);
        $deliverability = $measureDeliverability->forCampaign($campaign);
        $rateOf = fn (int $part, int $whole): float => $whole === 0 ? 0.0 : round($part / $whole * 100, 2);

        return response()->json(['data' => [
            'campaign' => $campaign->uuid,
            'recipients' => $summary->recipientCounts($campaign),
            'deliveries' => [
                ...$deliveries,
                'open_rate' => $rateOf($deliveries['opened'], $deliveries['sent']),
                'click_rate' => $rateOf($deliveries['clicked'], $deliveries['sent']),
            ],
            'machine_traffic' => $summary->machineTraffic($campaign),
            'deliverability' => [
                'complaints' => $deliverability['complaints'],
                'hard_bounces' => $deliverability['hard_bounces'],
                'soft_bounces' => $deliverability['soft_bounces'],
                'complaint_rate' => $deliverability['complaint_rate'],
                'bounce_rate' => $deliverability['bounce_rate'],
                'complaint_level' => $deliverability['complaint_level'],
                'bounce_level' => $deliverability['bounce_level'],
            ],
            'unsubscriptions' => [
                'total' => $unsubscriptions['total'],
                'reasons' => array_map(fn (array $row): array => ['reason' => $row['reason']?->value, 'count' => $row['count']], $unsubscriptions['reasons']),
            ],
            'top_links' => $summary->topLinks($campaign),
            'emails' => $summary->funnel($campaign),
            'hourly' => $summary->hourly($campaign),
        ]]);
    }

    /**
     * The attributes of the emails to create, each from its template (if any) with what the call sets on top.
     *
     * @param  list<array{template?: string|null, subject?: string|null, format?: string|null, body?: string|null, delay_value?: int, delay_unit?: string}>  $emails
     * @return list<array<string, mixed>>
     */
    private function emailsToCreate(array $emails): array
    {
        $templates = EmailTemplate::query()->whereIn('uuid', array_filter(array_column($emails, 'template')))->get()->keyBy('uuid');
        $attributes = [];
        $errors = [];

        foreach ($emails as $index => $email) {
            $template = isset($email['template']) ? $templates->get($email['template']) : null;
            $content = $template?->contentForEmail() ?? ['format' => $email['format'] ?? EmailFormat::Markdown->value];

            if (filled($email['body'] ?? null) || is_null($template)) {
                $content = ['format' => $email['format'] ?? EmailFormat::Markdown->value, 'body' => (string) ($email['body'] ?? ''), 'blocks' => null, 'email_layout_id' => $template?->email_layout_id];
            }

            $subject = trim((string) ($email['subject'] ?? '')) ?: (string) ($content['subject'] ?? '');

            if ($subject === '') {
                $errors["emails.{$index}.subject"] = __('api.campaigns.subject_required');
            }

            $attributes[] = [
                ...$content,
                'subject' => $subject,
                'delay_value' => (int) ($email['delay_value'] ?? 0),
                'delay_unit' => $email['delay_unit'] ?? DelayUnit::Days->value,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $attributes;
    }

    private function resource(Campaign $campaign): CampaignResource
    {
        return CampaignResource::make($campaign->fresh(['mailingLists', 'segment', 'sender', 'emails']) ?? $campaign);
    }
}
