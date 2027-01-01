<?php

namespace App\Models;

use Database\Factories\SenderFactory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * An SMTP connection campaigns can be sent through, besides the default one of the system settings (Mail tab), which
 * also sends every other email (confirmations, notifications). A campaign goes out through one chosen sender, or
 * through all the active ones in turn (see Campaign::$rotates_senders). Each sender has its own sending limits, like
 * the default one (see campaigns:send-due), and may have its own sender address.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $host
 * @property int|null $port empty: 587, or 465 with SSL
 * @property string $encryption "tls" (STARTTLS required), "ssl" (implicit TLS) or "none"
 * @property string|null $username
 * @property string|null $password stored encrypted
 * @property string|null $from_address empty: the sender address of the system settings
 * @property string|null $from_name
 * @property int|null $per_minute
 * @property int|null $per_hour
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'host', 'port', 'encryption', 'username', 'password', 'from_address', 'from_name', 'per_minute', 'per_hour', 'is_active'])]
#[Hidden(['password'])]
class Sender extends Model
{
    /** @use HasFactory<SenderFactory> */
    use HasFactory, HasUuids;

    /**
     * The encryption choices.
     */
    public const array ENCRYPTIONS = ['tls', 'ssl', 'none'];

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'encryption' => 'tls',
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'password' => 'encrypted',
            'per_minute' => 'integer',
            'per_hour' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * @return HasMany<CampaignDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(CampaignDelivery::class);
    }

    /**
     * The name of the mailer that sends through this connection.
     */
    public function mailerName(): string
    {
        return 'sender-'.$this->id;
    }

    /**
     * A mailer that sends through this connection, with its sender address if it has one. It is registered under
     * mailerName(), so a queue worker keeps using its connection; saving a sender restarts the workers, so they pick
     * up the change (see the senders form page).
     */
    public function mailer(): Mailer
    {
        config(['mail.mailers.'.$this->mailerName() => $this->mailerConfig()]);

        return Mail::mailer($this->mailerName());
    }

    /**
     * @return array<string, mixed>
     */
    private function mailerConfig(): array
    {
        return array_filter([
            'transport' => 'smtp',
            'host' => $this->host,
            'port' => $this->port ?? ($this->encryption === 'ssl' ? 465 : 587),
            'username' => $this->username,
            'password' => $this->password,
            'timeout' => 30,
            ...match ($this->encryption) {
                'ssl' => ['scheme' => 'smtps'],
                'none' => ['scheme' => 'smtp', 'auto_tls' => false],
                default => ['scheme' => 'smtp', 'require_tls' => true],
            },
            'from' => filled($this->from_address)
                ? ['address' => $this->from_address, 'name' => $this->from_name ?? config('mail.from.name')]
                : null,
        ], fn (mixed $value): bool => ! is_null($value));
    }
}
