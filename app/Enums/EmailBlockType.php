<?php

namespace App\Enums;

use App\Mail\MergeTags;
use Closure;

/**
 * The kinds of block the drag and drop email editor puts an email together from.
 *
 * Every block can be shown to everyone, or only to the members of a segment, or only to those outside it (the
 * CONDITION_DEFAULTS settings, see EmailContent::blocks()).
 */
enum EmailBlockType: string
{
    case Heading = 'heading';
    case Text = 'text';
    case Button = 'button';
    case Image = 'image';
    case Columns = 'columns';
    case Video = 'video';
    case Social = 'social';
    case Divider = 'divider';
    case Spacer = 'spacer';

    public const array ALIGNMENTS = ['left', 'center', 'right'];

    /**
     * Who sees a block: everyone, the members of its segment, or those outside it.
     */
    public const array AUDIENCES = ['everyone', 'segment', 'not_segment'];

    /**
     * The settings of the audience every block has.
     */
    public const array CONDITION_DEFAULTS = ['show_to' => 'everyone', 'segment_id' => null];

    /**
     * A columns block always keeps three columns; its count says how many of them the email shows.
     */
    public const int MAX_COLUMNS = 3;

    /**
     * The social networks of the social block, in the order the icons are shown. Their icons are in
     * public/images/social.
     */
    public const array SOCIAL_NETWORKS = ['facebook', 'instagram', 'linkedin', 'x', 'youtube', 'tiktok'];

    public function label(): string
    {
        return __('campaigns.blocks.types.'.$this->value);
    }

    /**
     * The name of the icon (resources/views/components/icon) shown for the block in the editor.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Heading => 'h1',
            self::Text => 'bars-3-bottom-left',
            self::Button => 'cursor-arrow-rays',
            self::Image => 'photo',
            self::Columns => 'view-columns',
            self::Video => 'play-circle',
            self::Social => 'share',
            self::Divider => 'minus',
            self::Spacer => 'arrows-up-down',
        };
    }

    /**
     * The settings of a new block of this kind, the settings of its audience included.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        $defaults = match ($this) {
            self::Heading => ['text' => __('campaigns.blocks.defaults.heading'), 'level' => 1, 'align' => 'left'],
            self::Text => ['text' => __('campaigns.blocks.defaults.text'), 'align' => 'left'],
            self::Button => ['label' => __('campaigns.blocks.defaults.button'), 'url' => 'https://', 'align' => 'center'],
            self::Image => ['src' => '', 'alt' => '', 'url' => '', 'align' => 'center'],
            self::Columns => ['count' => 2, 'cells' => array_fill(0, self::MAX_COLUMNS, self::cellDefaults())],
            self::Video => ['url' => '', 'src' => '', 'alt' => '', 'align' => 'center'],
            self::Social => [...array_fill_keys(self::SOCIAL_NETWORKS, ''), 'align' => 'center'],
            self::Divider => [],
            self::Spacer => ['height' => 24],
        };

        return [...$defaults, ...self::CONDITION_DEFAULTS];
    }

    /**
     * The settings of a column of a columns block.
     *
     * @return array{text: string, src: string, alt: string, url: string}
     */
    public static function cellDefaults(): array
    {
        return ['text' => __('campaigns.blocks.defaults.text'), 'src' => '', 'alt' => '', 'url' => ''];
    }

    /**
     * The validation rules of the block's settings, keyed by setting. The segment of the audience is checked by the
     * editor, as whether it is needed depends on the block (see EditsEmailContent::blockRules()).
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $align = ['required', 'in:'.implode(',', self::ALIGNMENTS)];
        $optionalUrl = ['nullable', 'url:http,https', 'max:2000'];

        $rules = match ($this) {
            self::Heading => ['text' => ['required', 'string', 'max:255'], 'level' => ['required', 'integer', 'in:1,2'], 'align' => $align],
            self::Text => ['text' => ['required', 'string', 'max:20000'], 'align' => $align],
            self::Button => ['label' => ['required', 'string', 'max:100'], 'url' => ['required', 'url:http,https', 'max:2000'], 'align' => $align],
            self::Image => ['src' => ['required', 'string', 'max:2000', self::imageAddressRule()], 'alt' => ['nullable', 'string', 'max:255'], 'url' => $optionalUrl, 'align' => $align],
            self::Columns => [
                'count' => ['required', 'integer', 'between:2,'.self::MAX_COLUMNS],
                'cells' => ['required', 'array', 'size:'.self::MAX_COLUMNS],
                'cells.*.text' => ['nullable', 'string', 'max:5000'],
                'cells.*.src' => ['nullable', 'string', 'max:2000', self::imageAddressRule()],
                'cells.*.alt' => ['nullable', 'string', 'max:255'],
                'cells.*.url' => $optionalUrl,
            ],
            self::Video => ['url' => ['required', 'url:http,https', 'max:2000'], 'src' => ['required', 'string', 'max:2000', self::imageAddressRule()], 'alt' => ['nullable', 'string', 'max:255'], 'align' => $align],
            self::Social => [...array_fill_keys(self::SOCIAL_NETWORKS, $optionalUrl), 'align' => $align],
            self::Divider => [],
            self::Spacer => ['height' => ['required', 'integer', 'min:8', 'max:120']],
        };

        return [...$rules, 'show_to' => ['nullable', 'in:'.implode(',', self::AUDIENCES)]];
    }

    /**
     * The address of an image: a web address, or the tag of a site logo ({{ logo }} or {{ logo_dark }}).
     */
    private static function imageAddressRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $value = trim((string) $value);

            if ($value === '' || MergeTags::isLogoTag($value)) {
                return;
            }

            if (filter_var($value, FILTER_VALIDATE_URL) === false || ! preg_match('~^https?://~i', $value)) {
                $fail('validation.url')->translate();
            }
        };
    }
}
