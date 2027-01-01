<?php

namespace App\Jobs;

use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\WebhookEvent;
use App\Mail\CampaignMail;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\DB;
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

    /**
     * Kept as the error of a delivery an interrupted attempt left unfinished: the outcome of its sending is not known.
     */
    private const string INTERRUPTED_SENDING_NOTE = 'The sending was interrupted before its outcome was recorded. It is taken as sent and not sent again, so the subscriber does not get it twice.';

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

        // The email was deleted: pick the right one instead.
        if (is_null($email)) {
            $recipient->scheduleNextEmail();
            $campaign->completeIfFinished();

            return;
        }

        $delivery = $this->startDelivery($email, CampaignDeliveryStatus::Sending);

        // An earlier attempt got this far already (e.g. a retried job).
        if (! $delivery->wasRecentlyCreated) {
            $this->continueAfterEarlierAttempt($delivery);

            return;
        }

        try {
            // Through the sender it was queued for (see campaigns:send-due), or the default one.
            $pendingMail = is_null($recipient->sender) ? Mail::to($recipient->subscriber->email) : $recipient->sender->mailer()->to($recipient->subscriber->email);
            $pendingMail->send(new CampaignMail($email, $recipient));
        } catch (Throwable $exception) {
            // The mail server did not take it: the next attempt may send it again.
            $delivery->delete();

            throw $exception;
        }

        $this->finishDelivery($delivery, CampaignDeliveryStatus::Sent);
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

        $error = $exception?->getMessage();
        $delivery = $this->startDelivery($email, CampaignDeliveryStatus::Failed, $error);

        if (! $delivery->wasRecentlyCreated) {
            $this->continueAfterEarlierAttempt($delivery);

            return;
        }

        $this->finishDelivery($delivery, CampaignDeliveryStatus::Failed, $error);
    }

    /**
     * The delivery is recorded before the email is sent. The unique index of the recipient and the email lets only one
     * attempt create it, so two jobs running at the same time cannot both send the email either.
     */
    private function startDelivery(CampaignEmail $email, CampaignDeliveryStatus $status, ?string $error = null): CampaignDelivery
    {
        $recipient = $this->recipient;

        return $recipient->deliveries()->createOrFirst(['campaign_email_id' => $email->id], [
            'campaign_id' => $recipient->campaign_id,
            'sender_id' => $recipient->sender_id,
            'subject' => $email->subjectFor($recipient),
            'subject_variant' => $email->testedSubjectVariantFor($recipient),
            'status' => $status,
            'error' => is_null($error) ? null : Str::limit($error, 1000),
            'sent_at' => now(),
        ]);
    }

    /**
     * The email was already recorded by an earlier attempt. One that stopped while sending it (the worker was killed,
     * or the database failed after the mail server took it) may well have reached the subscriber: it is taken as sent,
     * as getting a newsletter twice is worse than a missing statistic. Otherwise only the next email is scheduled.
     */
    private function continueAfterEarlierAttempt(CampaignDelivery $delivery): void
    {
        if ($delivery->status === CampaignDeliveryStatus::Sending) {
            $this->finishDelivery($delivery, CampaignDeliveryStatus::Sent, self::INTERRUPTED_SENDING_NOTE);

            return;
        }

        $this->recipient->scheduleNextEmail();
        $this->recipient->campaign->completeIfFinished();
    }

    /**
     * The outcome and the recipient's next email are saved together, so a failure in between cannot leave the
     * recipient waiting for an email they already got.
     */
    private function finishDelivery(CampaignDelivery $delivery, CampaignDeliveryStatus $status, ?string $error = null): void
    {
        $recipient = $this->recipient;

        DB::transaction(function () use ($delivery, $status, $error, $recipient): void {
            $delivery->update([
                'status' => $status,
                'error' => is_null($error) ? null : Str::limit($error, 1000),
            ]);

            $recipient->update(['waiting_since' => $delivery->sent_at, 'last_sent_at' => $delivery->sent_at]);
            $recipient->scheduleNextEmail();
        });

        $delivery->announce(
            $status === CampaignDeliveryStatus::Sent ? WebhookEvent::EmailSent : WebhookEvent::EmailFailed,
            $status === CampaignDeliveryStatus::Failed ? ['error' => $delivery->error] : [],
        );

        // The last email of the last recipient completes the campaign.
        $recipient->campaign->completeIfFinished();
    }
}
