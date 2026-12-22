<?php

namespace App\Http\Resources\V1;

use App\Models\Subscriber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A subscriber as the API and the webhooks show them.
 *
 * @mixin Subscriber
 */
class SubscriberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'email' => $this->email,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'status' => $this->status->value,
            // An empty object, not an empty list, so the field always has the same type.
            'attributes' => $this->resource->getAttribute('attributes') ?: (object) [],
            'lists' => MailingListResource::collection($this->whenLoaded('mailingLists')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
