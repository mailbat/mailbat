<?php

namespace App\Models;

use App\Enums\MachineTrafficReason;
use Database\Factories\CampaignClickFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One click on a link of a campaign email. A click of a machine (a link scanner, see DetectMachineTraffic) is kept too,
 * with the reason it was taken for one; only the others count in the statistics (see scopeByPeople()).
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $campaign_delivery_id
 * @property string $url
 * @property Carbon $clicked_at
 * @property MachineTrafficReason|null $machine_reason
 * @property-read Campaign $campaign
 * @property-read CampaignDelivery $delivery
 */
#[Fillable(['campaign_id', 'url', 'clicked_at', 'machine_reason'])]
class CampaignClick extends Model
{
    /** @use HasFactory<CampaignClickFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'clicked_at' => 'datetime',
            'machine_reason' => MachineTrafficReason::class,
        ];
    }

    /**
     * The clicks taken for the recipients', not a machine's.
     *
     * @param  Builder<self>  $query
     */
    public function scopeByPeople(Builder $query): void
    {
        $query->whereNull('machine_reason');
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * @return BelongsTo<CampaignDelivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(CampaignDelivery::class, 'campaign_delivery_id');
    }
}
