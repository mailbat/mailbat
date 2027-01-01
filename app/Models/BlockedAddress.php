<?php

namespace App\Models;

use Database\Factories\BlockedAddressFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An email address or a domain that is never sent mail and cannot subscribe: not through the forms, the API, the
 * import or the subscriber form (see NotBlocked), and no campaign or confirmation email goes to it. A domain blocks its
 * subdomains too, so "example.com" blocks "anna@mail.example.com".
 *
 * The subscribers already stored with a blocked address keep their status; they just get no more mail.
 *
 * @property int $id
 * @property string $value an address ("anna@example.com") or a domain ("example.com"), in lower case
 * @property string|null $reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['value', 'reason'])]
class BlockedAddress extends Model
{
    /** @use HasFactory<BlockedAddressFactory> */
    use HasFactory;

    /**
     * The entry as stored: an address or a domain in lower case, a leading "@" or "*." dropped. Null when it is neither.
     */
    public static function normalize(string $entry): ?string
    {
        $entry = mb_strtolower(trim($entry));
        $entry = (string) preg_replace('/^(\*\.|@)/', '', $entry);

        if (str_contains($entry, '@')) {
            return filter_var($entry, FILTER_VALIDATE_EMAIL) !== false && mb_strlen($entry) <= 255 ? $entry : null;
        }

        return preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $entry) === 1 ? $entry : null;
    }

    public static function isBlocked(string $email): bool
    {
        return self::blockedAmong([$email]) !== [];
    }

    /**
     * The blocked addresses among the given ones, in lower case, as keys; one query for all of them.
     *
     * @param  list<string>  $emails
     * @return array<string, true>
     */
    public static function blockedAmong(array $emails): array
    {
        $candidatesByEmail = [];

        foreach ($emails as $email) {
            $email = mb_strtolower(trim($email));
            $candidatesByEmail[$email] = self::entriesMatching($email);
        }

        $candidates = array_values(array_unique(array_merge(...array_values($candidatesByEmail) ?: [[]])));

        if ($candidates === []) {
            return [];
        }

        $blockedEntries = array_flip(self::query()->whereIn('value', $candidates)->pluck('value')->all());
        $blocked = [];

        foreach ($candidatesByEmail as $email => $entries) {
            foreach ($entries as $entry) {
                if (isset($blockedEntries[$entry])) {
                    $blocked[$email] = true;

                    break;
                }
            }
        }

        return $blocked;
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeSearch(Builder $query, string $search): void
    {
        $query->when(trim($search) !== '', fn (Builder $query) => $query->where('value', 'like', '%'.mb_strtolower(trim($search)).'%'));
    }

    /**
     * The entries that would block the address: the address itself, its domain and every parent domain of it.
     *
     * @return list<string>
     */
    private static function entriesMatching(string $email): array
    {
        $at = strrpos($email, '@');

        if ($at === false) {
            return [];
        }

        $entries = [$email];
        $labels = explode('.', substr($email, $at + 1));

        while (count($labels) >= 2) {
            $entries[] = implode('.', $labels);
            array_shift($labels);
        }

        return $entries;
    }
}
