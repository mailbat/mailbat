<?php

namespace App\Actions;

use App\Models\Campaign;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Starts a draft campaign now, or schedules it, for the REST API and the MCP server. The caller checks that the
 * campaign is a draft (the API answers 409 when it is not); this checks the rest and says what is missing with a
 * ValidationException.
 */
class StartCampaign
{
    /**
     * @param  array<string, mixed>  $input  scheduled_at: when to start by itself, at least a minute from now (only a broadcast)
     * @return int|null the number of subscribers enrolled, or null if the campaign was scheduled
     *
     * @throws ValidationException
     */
    public function __invoke(Campaign $campaign, array $input = []): ?int
    {
        $data = Validator::validate($input, [
            'scheduled_at' => ['sometimes', 'nullable', 'date', 'after:'.now()->addMinute()->toIso8601String()],
        ]);

        if (! $campaign->canBeStarted()) {
            throw ValidationException::withMessages(['campaign' => __('campaigns.lifecycle.start_requirements')]);
        }

        if (isset($data['scheduled_at'])) {
            if (! $campaign->canBeScheduled()) {
                throw ValidationException::withMessages(['scheduled_at' => __('api.campaigns.not_schedulable')]);
            }

            $campaign->schedule(Carbon::parse($data['scheduled_at']));

            return null;
        }

        return $campaign->start();
    }
}
