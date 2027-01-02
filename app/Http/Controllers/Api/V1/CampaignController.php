<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\CreateCampaignDraft;
use App\Actions\ReportCampaignStatistics;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CampaignResource;
use App\Models\Campaign;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The campaigns through the API: list and read them, create a draft with its emails, start (or schedule), pause,
 * resume and stop it, and read its statistics. A call that does not fit the status of the campaign (e.g. pausing a
 * draft) answers 409.
 */
class CampaignController extends Controller
{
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
    public function store(Request $request, CreateCampaignDraft $createCampaignDraft): JsonResponse
    {
        return $this->resource($createCampaignDraft($request->all()))->response()->setStatusCode(201);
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
     * The figures of the statistics page (see ReportCampaignStatistics).
     */
    public function stats(Campaign $campaign, ReportCampaignStatistics $statistics): JsonResponse
    {
        return response()->json(['data' => $statistics($campaign)]);
    }

    private function resource(Campaign $campaign): CampaignResource
    {
        return CampaignResource::make($campaign->fresh(['mailingLists', 'segment', 'sender', 'emails']) ?? $campaign);
    }
}
