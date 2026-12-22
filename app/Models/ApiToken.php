<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\ApiTokenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A key an external system calls the REST API with ("Authorization: Bearer ..."). Only a hash of the token is stored:
 * the token itself is shown once, when it is created.
 *
 * @property int $id
 * @property string $uuid
 * @property int $user_id the user who created it
 * @property string $name
 * @property string $token_hash
 * @property string $token_hint the last characters of the token, to tell the tokens apart in the list
 * @property list<string> $abilities the ApiAbility values the token may use
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'name', 'abilities', 'expires_at'])]
#[Hidden(['token_hash'])]
class ApiToken extends Model
{
    /** @use HasFactory<ApiTokenFactory> */
    use HasFactory, HasUuids;

    /**
     * The start of every token, so a leaked one is easy to recognize (and to find by secret scanners).
     */
    public const string PREFIX = 'mb_';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'abilities' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * Create a token and return it with its plain text, which is not stored and cannot be read again.
     *
     * @param  list<string>  $abilities  ApiAbility values
     * @return array{0: self, 1: string} the token and its plain text
     */
    public static function issue(User $user, string $name, array $abilities, ?CarbonInterface $expiresAt = null): array
    {
        $plainText = self::PREFIX.Str::random(40);

        $token = new self(['user_id' => $user->id, 'name' => $name, 'abilities' => $abilities, 'expires_at' => $expiresAt]);
        $token->token_hash = self::hash($plainText);
        $token->token_hint = substr($plainText, -4);
        $token->save();

        return [$token, $plainText];
    }

    /**
     * The token with the given plain text, if there is one.
     */
    public static function findByPlainText(string $plainText): ?self
    {
        return self::query()->where('token_hash', self::hash($plainText))->first();
    }

    public static function hash(string $plainText): string
    {
        return hash('sha256', $plainText);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return ! is_null($this->expires_at) && $this->expires_at->isPast();
    }

    public function can(string $ability): bool
    {
        return in_array($ability, $this->abilities, true);
    }

    /**
     * The uuid is the public identifier; the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }
}
