<?php

namespace App\Http\Resources\V1;

use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\MailingList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A campaign as the API shows it. The emails of its sequence (without their content) only when loaded, e.g. for one
 * campaign.
 *
 * @mixin Campaign
 */
class CampaignResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'type' => $this->type->value,
            'status' => $this->status->value,
            'lists' => $this->whenLoaded('mailingLists', fn () => $this->mailingLists->map(fn (MailingList $list): array => ['id' => $list->uuid, 'name' => $list->name])->values()),
            'segment' => $this->whenLoaded('segment', fn () => $this->segment ? ['id' => $this->segment->uuid, 'name' => $this->segment->name] : null),
            'sender' => $this->whenLoaded('sender', fn () => $this->sender?->uuid),
            'rotates_senders' => $this->rotates_senders,
            'tracks_opens' => $this->tracks_opens,
            'emails' => $this->whenLoaded('emails', fn () => $this->emails->values()->map(fn (CampaignEmail $email, int $index): array => [
                'position' => $index + 1,
                'subject' => $email->subject,
                'format' => $email->format->value,
                'delay_value' => $email->delay_value,
                'delay_unit' => $email->delay_unit->value,
            ])),
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'paused_at' => $this->paused_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'stopped_at' => $this->stopped_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
