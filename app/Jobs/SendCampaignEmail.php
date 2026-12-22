<?php

namespace App\Jobs;

use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Mail\CampaignMail;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends a recipient the email of the campaign they are waiting for, records the delivery and schedules the next one.
 * The scheduler (campaigns:send-due) dispatches it once the email is due.
 */
#[Tries(3)]
#[Backoff([60, 300])]
#[DeleteWhenMissingModels]
class SendCampaignEmail implements ShouldQueue
{
    use Queueable;

    public function __construct(public CampaignRecipient $recipient) {}

    public function handle(): void
    {
        $recipient = $this->recipient;
        $campaign = $recipient->campaign;

        // Taken off the queue: it no longer counts as waiting in the queue for the sending limits (see campaigns:send-due).
        if (! is_null($recipient->queued_at)) {
            $recipient->update(['queued_at' => null]);
        }

        if ($recipient->status !== CampaignRecipientStatus::Active) {
            return;
        }

        // Paused since it was dispatched: due again right away, which resume() pushes back by the pause.
        if ($campaign->status !== CampaignStatus::Active) {
            $recipient->update(['next_send_at' => now()]);

            return;
        }

        if (! $recipient->isEligible()) {
            $recipient->cancel();
            $campaign->completeIfFinished();

            return;
        }

        $email = $recipient->nextEmail;

        // The email was deleted or already delivered (e.g. a retried job): pick the right one instead.
        if (is_null($email) || $recipient->deliveries()->where('campaign_email_id', $email->id)->exists()) {
            $recipient->scheduleNextEmail();
            $campaign->completeIfFinished();

            return;
        }

        Mail::to($recipient->subscriber->email)->send(new CampaignMail($email, $recipient));

        $this->recordDelivery($email, CampaignDeliveryStatus::Sent);
    }

    /**
     * Every attempt failed: record it and go on with the next email, so one bad send does not stop the sequence.
     */
    public function failed(?Throwable $exception): void
    {
        $email = $this->recipient->nextEmail;

        if (is_null($email)) {
            $this->recipient->scheduleNextEmail();
            $this->recipient->campaign->completeIfFinished();

            return;
        }

        $this->recordDelivery($email, CampaignDeliveryStatus::Failed, $exception?->getMessage());
    }

    private function recordDelivery(CampaignEmail $email, CampaignDeliveryStatus $status, ?string $error = null): void
    {
        $recipient = $this->recipient;

        $recipient->deliveries()->firstOrCreate(['campaign_email_id' => $email->id], [
            'campaign_id' => $recipient->campaign_id,
            'subject' => $email->subjectFor($recipient),
            'subject_variant' => $email->testedSubjectVariantFor($recipient),
            'status' => $status,
            'error' => is_null($error) ? null : Str::limit($error, 1000),
            'sent_at' => now(),
        ]);

        $recipient->update(['waiting_since' => now(), 'last_sent_at' => now()]);
        $recipient->scheduleNextEmail();

        // The last email of the last recipient completes the campaign.
        $recipient->campaign->completeIfFinished();
    }
}
