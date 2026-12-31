<?php

namespace App\Mail;

use App\Enums\EmailBlockType;
use App\Enums\EmailFormat;
use App\Models\CampaignEmail;
use Illuminate\Mail\Markdown;

/**
 * The content of a campaign email as HTML and as plain text, whichever format it is written in. With merge tags given
 * their tags are replaced in both; without them the tags stay as they are written (e.g. for the editor).
 */
final class EmailContent
{
    public function __construct(private readonly CampaignEmail $email, private readonly ?MergeTags $mergeTags = null) {}

    /**
     * Whether the email is a whole HTML document of its own, sent without the mail theme around it.
     */
    public function isHtmlDocument(): bool
    {
        return $this->email->format === EmailFormat::Html
            && preg_match('~<(?:html|body)[\s>]~i', $this->email->body) === 1;
    }

    /**
     * The content as an HTML fragment for the mail theme (or the whole document, see isHtmlDocument()).
     */
    public function html(): string
    {
        $html = match ($this->email->format) {
            EmailFormat::Markdown => Markdown::parse(MergeTags::compactedInMarkdownLinks($this->email->body))->toHtml(),
            EmailFormat::Html => $this->email->body,
            EmailFormat::Text => collect(preg_split('/\R{2,}/', trim($this->email->body)) ?: [])
                ->map(fn (string $paragraph): string => '<p>'.nl2br(e($paragraph), false).'</p>')
                ->implode("\n"),
            EmailFormat::Blocks => view('mail.blocks', ['blocks' => $this->blocks()])->render(),
        };

        return $this->mergeTags?->inHtml($html) ?? $html;
    }

    /**
     * Whether the email uses the tag, in its content or in the layout it is sent in, as it is written.
     */
    public function usesTag(string $key): bool
    {
        $source = match ($this->email->format) {
            EmailFormat::Blocks => (string) json_encode($this->email->blocks ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => $this->email->body,
        };

        $source .= "\n".$this->email->layoutToSendIn()?->html;

        return in_array($key, MergeTags::keysIn(rawurldecode($source)), true);
    }

    /**
     * The content as plain text, for the text part of the email.
     */
    public function text(): string
    {
        return match ($this->email->format) {
            EmailFormat::Markdown, EmailFormat::Text => trim($this->mergeTags?->inText($this->email->body) ?? $this->email->body),
            default => self::plainTextOf($this->html()),
        };
    }

    /**
     * The blocks with their settings completed from the defaults, unknown kinds left out.
     *
     * @return list<array<string, mixed>>
     */
    public function blocks(): array
    {
        $blocks = [];

        foreach ($this->email->blocks ?? [] as $block) {
            $type = EmailBlockType::tryFrom((string) ($block['type'] ?? ''));

            if ($type !== null) {
                $blocks[] = [...$type->defaults(), ...$block, 'type' => $type];
            }
        }

        return $blocks;
    }

    /**
     * A readable plain text version of HTML: block ends become line breaks, links keep their address.
     */
    public static function plainTextOf(string $html): string
    {
        $html = preg_replace('~<(script|style|head)\b.*?</\1>~is', '', $html) ?? $html;
        $html = preg_replace_callback(
            '~<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>~is',
            function (array $match): string {
                $label = trim(strip_tags($match[3]));
                $url = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5);

                return $label === '' || $label === $url ? $url : $label.' ('.$url.')';
            },
            $html,
        ) ?? $html;
        $html = preg_replace('~<br\s*/?>~i', "\n", $html) ?? $html;
        $html = preg_replace('~<hr[^>]*>~i', "\n-----\n", $html) ?? $html;
        $html = preg_replace('~<li[^>]*>~i', "\n- ", $html) ?? $html;
        $html = preg_replace('~</(p|div|h[1-6]|ul|ol|table|tr|blockquote)>~i', "\n\n", $html) ?? $html;

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */', "\n", $text) ?? $text;

        return trim(preg_replace('/\n{3,}/', "\n\n", $text) ?? $text);
    }
}
