<?php

namespace App\Models;

use App\Casts\SettingValue;
use App\Enums\SettingField;
use Database\Factories\SettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * A key-value setting in a group, addressed as "{group}.{key}", e.g. "site.name".
 *
 * Usage:
 *     Setting::setValue('site.name', 'Mailbat');
 *     Setting::setValue('mail.password', 'secret', encrypted: true);
 *     Setting::getValue('site.name', 'Default');
 *     Setting::forGroup('site'); // ['name' => 'Mailbat', ...]
 *
 * @property int $id
 * @property string $group
 * @property string $key
 * @property mixed $value
 * @property bool $is_encrypted
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['group', 'key', 'is_encrypted', 'value'])]
#[Hidden(['value'])]
class Setting extends Model
{
    /** @use HasFactory<SettingFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => SettingValue::class,
        ];
    }

    /**
     * Changing whether the setting is encrypted re-encodes the stored value, so the order in which
     * "value" and "is_encrypted" are filled does not matter.
     *
     * @return Attribute<bool, mixed>
     */
    protected function isEncrypted(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $isEncrypted): bool => (bool) $isEncrypted,
            set: function (mixed $isEncrypted, array $attributes): array {
                $isEncrypted = (bool) $isEncrypted;
                $wasEncrypted = (bool) ($attributes['is_encrypted'] ?? false);
                $storedValue = $attributes['value'] ?? null;

                if ($isEncrypted !== $wasEncrypted && ! is_null($storedValue)) {
                    $storedValue = SettingValue::encode(SettingValue::decode($storedValue, $wasEncrypted), $isEncrypted);
                }

                return ['is_encrypted' => $isEncrypted, 'value' => $storedValue];
            },
        );
    }

    /**
     * The value of the setting, or the default when it is not stored.
     */
    public static function getValue(string $name, mixed $default = null): mixed
    {
        [$group, $key] = self::parseName($name);

        $setting = self::query()->where('group', $group)->where('key', $key)->first();

        return $setting ? $setting->value : $default;
    }

    /**
     * The timezone times are entered and shown in (campaign schedules). Everything is stored in UTC; this is only how
     * people read it.
     */
    public static function timezone(): string
    {
        $timezone = (string) self::getValue(SettingField::SiteTimezone->value, SettingField::SiteTimezone->default());

        return in_array($timezone, \DateTimeZone::listIdentifiers(), true) ? $timezone : (string) SettingField::SiteTimezone->default();
    }

    /**
     * Whether the opening of emails is tracked at all (a tracking image in each email). A campaign can switch it off
     * for itself, but cannot switch it on when it is off here.
     */
    public static function tracksOpens(): bool
    {
        return self::getValue(SettingField::TrackingOpens->value, SettingField::TrackingOpens->default()) !== 'disabled';
    }

    /**
     * Store the setting. Leaving $encrypted null keeps an existing setting's encryption (new ones are not encrypted),
     * so updating a secret never stores it in plain text by accident.
     */
    public static function setValue(string $name, mixed $value, ?bool $encrypted = null): self
    {
        [$group, $key] = self::parseName($name);

        $setting = self::query()->firstOrNew(['group' => $group, 'key' => $key]);

        if (! is_null($encrypted)) {
            $setting->is_encrypted = $encrypted;
        }

        $setting->value = $value;
        $setting->save();

        return $setting;
    }

    /**
     * Whether the setting is stored.
     */
    public static function hasValue(string $name): bool
    {
        [$group, $key] = self::parseName($name);

        return self::query()->where('group', $group)->where('key', $key)->exists();
    }

    /**
     * Delete the setting.
     */
    public static function forget(string $name): void
    {
        [$group, $key] = self::parseName($name);

        self::query()->where('group', $group)->where('key', $key)->delete();
    }

    /**
     * Every setting of the group, decrypted, keyed by its key.
     *
     * @return array<string, mixed>
     */
    public static function forGroup(string $group): array
    {
        return self::query()
            ->where('group', $group)
            ->orderBy('key')
            ->get()
            ->mapWithKeys(fn (Setting $setting): array => [$setting->key => $setting->value])
            ->all();
    }

    /**
     * Split "{group}.{key}" into its parts; the key may contain further dots.
     *
     * @return array{0: string, 1: string}
     */
    private static function parseName(string $name): array
    {
        $parts = explode('.', $name, 2);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new InvalidArgumentException("The setting name [{$name}] must be in \"group.key\" form, e.g. \"site.name\".");
        }

        return [$parts[0], $parts[1]];
    }
}
