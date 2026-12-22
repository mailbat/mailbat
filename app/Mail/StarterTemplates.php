<?php

namespace App\Mail;

use App\Enums\EmailFormat;
use App\Models\EmailTemplate;
use InvalidArgumentException;

/**
 * The templates the template library offers out of the box, put together from blocks. Their texts follow the language
 * of the interface. Using one makes an own copy of it in the library, which can then be changed freely.
 */
final class StarterTemplates
{
    public const array KEYS = ['welcome', 'newsletter', 'offer'];

    /**
     * Every starter template, keyed by its key.
     *
     * @return array<string, EmailTemplate>
     */
    public static function all(): array
    {
        $templates = [];

        foreach (self::KEYS as $key) {
            $templates[$key] = self::make($key);
        }

        return $templates;
    }

    /**
     * An unsaved template made from a starter template; null for an unknown key.
     */
    public static function find(string $key): ?EmailTemplate
    {
        return in_array($key, self::KEYS, true) ? self::make($key) : null;
    }

    private static function make(string $key): EmailTemplate
    {
        $text = fn (string $field): string => __("content.starters.$key.$field");

        $blocks = match ($key) {
            'welcome' => [
                ['type' => 'heading', 'text' => $text('heading'), 'level' => 1, 'align' => 'left'],
                ['type' => 'text', 'text' => $text('text'), 'align' => 'left'],
                ['type' => 'button', 'label' => $text('button'), 'url' => 'https://example.com', 'align' => 'center'],
                ['type' => 'spacer', 'height' => 16],
                ['type' => 'text', 'text' => $text('signature'), 'align' => 'left'],
            ],
            'newsletter' => [
                ['type' => 'heading', 'text' => $text('heading'), 'level' => 1, 'align' => 'left'],
                ['type' => 'text', 'text' => $text('intro'), 'align' => 'left'],
                ['type' => 'divider'],
                ['type' => 'heading', 'text' => $text('first_heading'), 'level' => 2, 'align' => 'left'],
                ['type' => 'text', 'text' => $text('first_text'), 'align' => 'left'],
                ['type' => 'heading', 'text' => $text('second_heading'), 'level' => 2, 'align' => 'left'],
                ['type' => 'text', 'text' => $text('second_text'), 'align' => 'left'],
                ['type' => 'button', 'label' => $text('button'), 'url' => 'https://example.com', 'align' => 'left'],
            ],
            'offer' => [
                ['type' => 'heading', 'text' => $text('heading'), 'level' => 1, 'align' => 'center'],
                ['type' => 'text', 'text' => $text('text'), 'align' => 'center'],
                ['type' => 'button', 'label' => $text('button'), 'url' => 'https://example.com', 'align' => 'center'],
                ['type' => 'spacer', 'height' => 24],
                ['type' => 'text', 'text' => $text('fine_print'), 'align' => 'center'],
            ],
            default => throw new InvalidArgumentException("Unknown starter template: {$key}"),
        };

        return new EmailTemplate([
            'name' => $text('name'),
            'description' => $text('description'),
            'subject' => $text('subject'),
            'format' => EmailFormat::Blocks,
            'body' => '',
            'blocks' => array_map(fn (array $block, int $index): array => ['id' => 'b'.($index + 1), ...$block], $blocks, array_keys($blocks)),
        ]);
    }
}
