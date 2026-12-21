<?php

namespace App\Models;

use App\Enums\DelayUnit;
use Database\Factories\CampaignEmailFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One email of a campaign. It is sent after its delay: the first one counted from the start of the campaign,
 * every other one from the email before it.
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $position
 * @property string $subject
 * @property string $body
 * @property int $delay_value
 * @property DelayUnit $delay_unit
 * @property Carbon|null $dispatched_at When it went out to the recipients of a broadcast.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Campaign $campaign
 */
#[Fillable(['position', 'subject', 'body', 'delay_value', 'delay_unit', 'dispatched_at'])]
class CampaignEmail extends Model
{
    /** @use HasFactory<CampaignEmailFactory> */
    use HasFactory;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'delay_value' => 0,
        'delay_unit' => 'days',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'delay_value' => 'integer',
            'delay_unit' => DelayUnit::class,
            'dispatched_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * The wait before the email in minutes.
     */
    public function delayInMinutes(): int
    {
        return $this->delay_value * $this->delay_unit->minutes();
    }

    /**
     * Whether the email goes out right away, without a wait.
     */
    public function isImmediate(): bool
    {
        return $this->delay_value === 0;
    }
}
