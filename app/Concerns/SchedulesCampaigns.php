<?php

namespace App\Concerns;

use App\Models\Campaign;
use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * The start time input of the schedule dialog of a campaign, for the Livewire pages that have one.
 */
trait SchedulesCampaigns
{
    /**
     * The start time being entered, as a "datetime-local" value in the timezone of the system settings.
     */
    public string $scheduledAt = '';

    /**
     * Put the current start time of the campaign (if any) into the input.
     */
    protected function fillScheduledAt(Campaign $campaign): void
    {
        $this->scheduledAt = $campaign->scheduled_at?->copy()->setTimezone(Setting::timezone())->format('Y-m-d\TH:i') ?? '';
        $this->resetValidation();
    }

    /**
     * Validate the entered time and schedule the campaign for it. The time is read in the timezone of the system
     * settings and stored in UTC.
     *
     * @return bool Whether the campaign was scheduled; false when the input is wrong (the error is on "scheduledAt").
     */
    protected function scheduleAtEnteredTime(Campaign $campaign): bool
    {
        $this->validate([
            'scheduledAt' => ['required', 'date_format:Y-m-d\TH:i'],
        ], attributes: ['scheduledAt' => __('campaigns.schedule.start_time')]);

        $startAt = Carbon::createFromFormat('Y-m-d\TH:i', $this->scheduledAt, Setting::timezone());

        if ($startAt->lt(now()->addMinute())) {
            $this->addError('scheduledAt', __('campaigns.schedule.in_the_past'));

            return false;
        }

        $campaign->schedule($startAt);

        return true;
    }
}
