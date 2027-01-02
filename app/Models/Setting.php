<?php

namespace App\Models;

use App\Casts\SettingValue;
use App\Enums\LogoVariant;
use App\Enums\SettingField;
use Carbon\CarbonInterface;
use Database\Factories\SettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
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
     * Whether the opens and clicks of machines (link scanners, Apple Mail Privacy Protection) are left out of the
     * statistics (see DetectMachineTraffic).
     */
    public static function filtersMachineTraffic(): bool
    {
        return self::getValue(SettingField::TrackingMachineFilter->value, SettingField::TrackingMachineFilter->default()) !== 'disabled';
    }

    /**
     * The origins the redirect address of a new AI app (OAuth client of the MCP server) must start with, in the form of
     * the mcp.redirect_domains config; ['*'] lets any app register.
     *
     * @return list<string>
     */
    public static function mcpRedirectDomains(): array
    {
        if (self::getValue(SettingField::McpClients->value, SettingField::McpClients->default()) !== 'restricted') {
            return ['*'];
        }

        return SettingField::lines((string) self::getValue(SettingField::McpRedirectDomains->value, SettingField::McpRedirectDomains->default()));
    }

    /**
     * Whether the database and the files are backed up every night (see mailbat:backup).
     */
    public static function backsUpDaily(): bool
    {
        return self::getValue(SettingField::BackupsDaily->value, SettingField::BackupsDaily->default()) !== 'disabled';
    }

    /**
     * How many of the newest backups are kept; the older ones are deleted after each backup.
     */
    public static function backupsToKeep(): int
    {
        return max(1, (int) self::getValue(SettingField::BackupsKeep->value, SettingField::BackupsKeep->default()));
    }

    /**
     * How many days the records of a retention setting are kept; null when they are kept forever (the setting was
     * emptied).
     */
    public static function retentionDays(SettingField $field): ?int
    {
        $days = self::getValue($field->value, $field->default());

        return is_numeric($days) && (int) $days > 0 ? (int) $days : null;
    }

    /**
     * The time before which the records of a retention setting are deleted; null when they are kept forever.
     */
    public static function retentionCutoff(SettingField $field): ?CarbonInterface
    {
        $days = self::retentionDays($field);

        return is_null($days) ? null : now()->subDays($days);
    }

    /**
     * The folder of the image library's disk the logos are stored in.
     */
    public const string LOGO_DIRECTORY = 'branding';

    /**
     * The address of an uploaded logo, as the email clients load it; null when it is not uploaded. Without a dark mode
     * logo the dark one is the light one.
     */
    public static function logoUrl(LogoVariant $variant): ?string
    {
        $path = self::getValue($variant->settingName());

        if (is_string($path) && $path !== '') {
            return Storage::disk(EmailImage::DISK)->url($path);
        }

        return $variant === LogoVariant::Dark ? self::logoUrl(LogoVariant::Light) : null;
    }

    /**
     * Whether the logo itself is uploaded (the dark one does not count the light one).
     */
    public static function hasLogo(LogoVariant $variant): bool
    {
        return filled(self::getValue($variant->settingName()));
    }

    /**
     * Store an uploaded image as the logo, in place of the one before (whose file is deleted). The file gets a new
     * name each time, so the email clients never show an old logo from their cache.
     */
    public static function storeLogo(LogoVariant $variant, UploadedFile $file): void
    {
        $path = $file->storePublicly(self::LOGO_DIRECTORY, EmailImage::DISK);

        if ($path === false) {
            throw new InvalidArgumentException('The logo could not be stored.');
        }

        self::removeLogo($variant);
        self::setValue($variant->settingName(), $path, encrypted: false);
    }

    /**
     * Delete the logo and its file.
     */
    public static function removeLogo(LogoVariant $variant): void
    {
        $path = self::getValue($variant->settingName());

        if (is_string($path) && $path !== '') {
            Storage::disk(EmailImage::DISK)->delete($path);
        }

        self::forget($variant->settingName());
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
