<?php

namespace App\Http\Resources\V1;

use App\Models\TransactionalMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A transactional email as the API shows it. Neither its data nor its attachments are shown: they are not kept after
 * the sending.
 *
 * @mixin TransactionalMessage
 */
class TransactionalMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'template' => $this->template?->uuid,
            'to' => $this->to,
            'status' => $this->status->value,
            'error' => $this->error,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
