<?php

namespace App\Models;

use App\Enums\LogoVariant;
use App\Enums\SettingField;
use App\Mail\MergeTags;
use Database\Factories\EmailLayoutFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

/**
 * The frame of the emails: a whole HTML document (header, footer, colors, fonts) with the {{ content }} tag where the
 * content of an email goes. The emails that choose no layout get the default one, or the built-in mail theme when
 * there is no default. A plain text email, or an HTML email written as a whole document, gets no layout.
 *
 * The CSS of its <style> elements is inlined when an email is rendered, as many email clients ignore it otherwise.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $html
 * @property bool $is_default
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, CampaignEmail> $campaignEmails
 * @property-read Collection<int, EmailTemplate> $emailTemplates
 */
#[Fillable(['name', 'html', 'is_default'])]
class EmailLayout extends Model
{
    /** @use HasFactory<EmailLayoutFactory> */
    use HasFactory, HasUuids;

    /**
     * Where the content of the email goes in the layout.
     */
    public const string CONTENT_TAG = '{{ content }}';

    private const string CONTENT_TAG_PATTERN = '/\{\{\s*content\s*\}\}/i';

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_default' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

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
     * @return HasMany<CampaignEmail, $this>
     */
    public function campaignEmails(): HasMany
    {
        return $this->hasMany(CampaignEmail::class);
    }

    /**
     * @return HasMany<EmailTemplate, $this>
     */
    public function emailTemplates(): HasMany
    {
        return $this->hasMany(EmailTemplate::class);
    }

    /**
     * The layout of the emails that choose none, if there is one.
     */
    public static function default(): ?self
    {
        return self::query()->where('is_default', true)->oldest('id')->first();
    }

    /**
     * Make this the default layout; the one that was the default before no longer is.
     */
    public function makeDefault(): void
    {
        DB::transaction(function (): void {
            self::query()->whereKeyNot($this->getKey())->where('is_default', true)->update(['is_default' => false]);
            $this->update(['is_default' => true]);
        });
    }

    /**
     * Whether the HTML has the tag the content goes in.
     */
    public static function hasContentTag(string $html): bool
    {
        return preg_match(self::CONTENT_TAG_PATTERN, $html) === 1;
    }

    /**
     * The email: the content put into the layout at its {{ content }} tag, the merge tags of the layout replaced (the
     * content's own are replaced already), and the CSS inlined.
     */
    public function wrap(string $contentHtml, ?MergeTags $mergeTags = null): string
    {
        $parts = preg_split(self::CONTENT_TAG_PATTERN, $this->html, 2) ?: [$this->html];
        $parts = array_map(fn (string $part): string => $mergeTags?->inHtml($part) ?? $part, $parts);

        $html = count($parts) === 2 ? $parts[0].$contentHtml.$parts[1] : $parts[0].$contentHtml;

        return (new CssToInlineStyles)->convert($html);
    }

    /**
     * The HTML a new layout starts from: a simple, centered frame with a header (the site logo, if there is one) and a
     * footer.
     */
    public static function starterHtml(): string
    {
        return view('mail.starter-layout', [
            'siteName' => (string) Setting::getValue(SettingField::SiteName->value, SettingField::SiteName->default()),
            'hasLogo' => Setting::hasLogo(LogoVariant::Light),
            'hasDarkLogo' => Setting::hasLogo(LogoVariant::Light) && Setting::hasLogo(LogoVariant::Dark),
        ])->render();
    }
}
