<?php

namespace App\Enums;

/**
 * How the content of a campaign email is written.
 */
enum EmailFormat: string
{
    /**
     * Markdown text, styled with the mail theme.
     */
    case Markdown = 'markdown';

    /**
     * HTML: a fragment is put into the mail theme, a whole document (with <html> or <body>) is sent as it is.
     */
    case Html = 'html';

    /**
     * Plain text, sent without HTML: it cannot carry the open tracking image or tracked links.
     */
    case Text = 'text';

    /**
     * Blocks put together in the drag and drop editor, stored in the blocks column.
     */
    case Blocks = 'blocks';

    public function label(): string
    {
        return __('campaigns.formats.'.$this->value.'.label');
    }

    public function description(): string
    {
        return __('campaigns.formats.'.$this->value.'.description');
    }

    /**
     * Whether the content is written as text, in the body column (the blocks are kept apart).
     */
    public function isWritten(): bool
    {
        return $this !== self::Blocks;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_combine(
            array_column(self::cases(), 'value'),
            array_map(fn (self $format): string => $format->label(), self::cases()),
        );
    }
}
