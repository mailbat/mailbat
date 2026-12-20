<?php

namespace App\Models;

use Database\Factories\CampaignFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A sequence of emails sent to the subscribers of the chosen lists, one after the other, each after its own wait.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, MailingList> $mailingLists
 * @property-read Collection<int, CampaignEmail> $emails
 */
#[Fillable(['name'])]
class Campaign extends Model
{
    /** @use HasFactory<CampaignFactory> */
    use HasFactory, HasUuids;

    /**
     * The uuid is the public identifier in the URLs; the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * The lists whose subscribers receive the campaign.
     *
     * @return BelongsToMany<MailingList, $this>
     */
    public function mailingLists(): BelongsToMany
    {
        return $this->belongsToMany(MailingList::class)->withTimestamps();
    }

    /**
     * The emails of the campaign in the order they are sent.
     *
     * @return HasMany<CampaignEmail, $this>
     */
    public function emails(): HasMany
    {
        return $this->hasMany(CampaignEmail::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Move an email of the campaign to the given zero-based place of the sequence, renumbering the others.
     */
    public function moveEmail(CampaignEmail $email, int $position): void
    {
        $emailIds = $this->emails()->pluck('id')->reject(fn (int $id): bool => $id === $email->id)->values()->all();

        array_splice($emailIds, max(0, min($position, count($emailIds))), 0, [$email->id]);

        $this->renumberEmails($emailIds);
    }

    /**
     * Number the emails 1, 2, 3… in their current order, e.g. to close the gap a deleted one left.
     *
     * @param  list<int>|null  $emailIds  The ids in the wanted order; the current order when null.
     */
    public function renumberEmails(?array $emailIds = null): void
    {
        $emailIds ??= $this->emails()->pluck('id')->all();

        DB::transaction(function () use ($emailIds): void {
            foreach (array_values($emailIds) as $index => $emailId) {
                $this->emails()->getQuery()->whereKey($emailId)->update(['position' => $index + 1]);
            }
        });
    }
}
