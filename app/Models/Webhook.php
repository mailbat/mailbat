<?php

namespace App\Models;

use App\Actions\LookUpDnsRecords;
use App\Enums\WebhookEvent;
use Database\Factories\WebhookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * An address Mailbat calls (POST, JSON) when one of the chosen events happens. Each call is signed with the secret
 * of the webhook, see WebhookDelivery::headers().
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $url
 * @property string $secret the key the calls are signed with (stored encrypted)
 * @property list<string> $events WebhookEvent values
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, WebhookDelivery> $deliveries
 */
#[Fillable(['name', 'url', 'secret', 'events', 'is_active'])]
#[Hidden(['secret'])]
class Webhook extends Model
{
    /** @use HasFactory<WebhookFactory> */
    use HasFactory, HasUuids;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'events' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * A new random secret for signing.
     */
    public static function generateSecret(): string
    {
        return 'whsec_'.Str::random(40);
    }

    /**
     * Whether Mailbat may call the address: a http(s) address, and, outside a local environment, not one that points
     * into the server's own network (localhost, private and reserved IP addresses).
     */
    public static function isUrlAllowed(string $url): bool
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($host === '' || ! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        if (app()->isLocal()) {
            return true;
        }

        if ($scheme !== 'https') {
            return false;
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        return ! filter_var($host, FILTER_VALIDATE_IP) || self::isPublicAddress($host);
    }

    /**
     * Whether the IP address is reachable from the internet: not a loopback, private, link-local, shared (CGNAT) or
     * other reserved address, an IPv4 address written as IPv6 included.
     */
    public static function isPublicAddress(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /**
     * The address the call to the webhook goes to, looked up when it is made: the host of a hostname is checked by
     * what it points to, as anyone can point a name at the server's own network. Null when the host does not resolve,
     * false when it points (even with one of its addresses) into a private network.
     */
    public static function resolveAddress(string $url): string|false|null
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : app(LookUpDnsRecords::class)->addresses($host);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (! self::isPublicAddress($address)) {
                return false;
            }
        }

        return $addresses[0];
    }

    /**
     * The entry that makes curl connect to the checked address for the host of the URL ("host:port:address"), for the
     * CURLOPT_RESOLVE option, so the call goes to the address resolveAddress() checked.
     */
    public static function pinnedResolveEntry(string $url, string $address): string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $port = parse_url($url, PHP_URL_PORT) ?? (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80);

        return $host.':'.$port.':'.(str_contains($address, ':') ? '['.$address.']' : $address);
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /**
     * The active webhooks that subscribed to the event.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeListeningTo(Builder $query, WebhookEvent $event): Builder
    {
        return $query->where('is_active', true)->whereJsonContains('events', $event->value);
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
