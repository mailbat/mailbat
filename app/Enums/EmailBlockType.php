<?php

namespace App\Enums;

/**
 * The kinds of block the drag and drop email editor puts an email together from.
 */
enum EmailBlockType: string
{
    case Heading = 'heading';
    case Text = 'text';
    case Button = 'button';
    case Image = 'image';
    case Divider = 'divider';
    case Spacer = 'spacer';

    public const array ALIGNMENTS = ['left', 'center', 'right'];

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
            self::Divider => 'minus',
            self::Spacer => 'arrows-up-down',
        };
    }

    /**
     * The settings of a new block of this kind.
     *
     * @return array<string, string|int>
     */
    public function defaults(): array
    {
        return match ($this) {
            self::Heading => ['text' => __('campaigns.blocks.defaults.heading'), 'level' => 1, 'align' => 'left'],
            self::Text => ['text' => __('campaigns.blocks.defaults.text'), 'align' => 'left'],
            self::Button => ['label' => __('campaigns.blocks.defaults.button'), 'url' => 'https://', 'align' => 'center'],
            self::Image => ['src' => '', 'alt' => '', 'url' => '', 'align' => 'center'],
            self::Divider => [],
            self::Spacer => ['height' => 24],
        };
    }

    /**
     * The validation rules of the block's settings, keyed by setting.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $align = ['required', 'in:'.implode(',', self::ALIGNMENTS)];

        return match ($this) {
            self::Heading => ['text' => ['required', 'string', 'max:255'], 'level' => ['required', 'integer', 'in:1,2'], 'align' => $align],
            self::Text => ['text' => ['required', 'string', 'max:20000'], 'align' => $align],
            self::Button => ['label' => ['required', 'string', 'max:100'], 'url' => ['required', 'url:http,https', 'max:2000'], 'align' => $align],
            self::Image => ['src' => ['required', 'url:http,https', 'max:2000'], 'alt' => ['nullable', 'string', 'max:255'], 'url' => ['nullable', 'url:http,https', 'max:2000'], 'align' => $align],
            self::Divider => [],
            self::Spacer => ['height' => ['required', 'integer', 'min:8', 'max:120']],
        };
    }
}
