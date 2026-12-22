<?php

namespace App\Http\Resources\V1;

use App\Models\MailingList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A mailing list as the API and the webhooks show it.
 *
 * @mixin MailingList
 */
class MailingListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'description' => $this->description,
            'requires_double_opt_in' => $this->requires_double_opt_in,
            'is_archived' => $this->is_archived,
            'subscribers_count' => $this->whenCounted('subscribers'),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
