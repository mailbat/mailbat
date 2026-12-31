<?php

namespace App\Mail;

use App\Enums\LogoVariant;
use App\Models\Setting;
use App\Models\Subscriber;

/**
 * The personalisation of the campaign emails: a tag such as {{ first_name }} in the subject or the content is replaced
 * with the recipient's data, and a tag with a fallback, {{ first_name|Kedves olvasó }}, with the fallback when the
 * recipient has no such data. Besides the built-in tags (BUILT_IN_TAGS) every custom attribute of the subscribers can
 * be used by its key, e.g. {{ city }}. The {{ logo }} and {{ logo_dark }} tags are the addresses of the site's logos
 * (see the system settings), e.g. for <img src="{{ logo }}">.
 *
 * The tags are replaced in the rendered email, so a value is always escaped for where it ends up: as HTML in the HTML
 * part, URL-encoded inside a link address (e.g. https://example.com/?email={{ email }}), and as it is in the text part
 * and the subject.
 */
final class MergeTags
{
    /**
     * The tags every email has: the subscriber's data, the site's logos (SITE_TAGS) and the links of the recipient
     * (LINK_TAGS).
     *
     * @var list<string>
     */
    public const array BUILT_IN_TAGS = ['first_name', 'last_name', 'name', 'email', 'logo', 'logo_dark', ...self::LINK_TAGS];

    /**
     * The tags of the recipient's own links, which the campaign email fills in (see CampaignMail::mergeTags()). An
     * email that uses one gets no automatic link of the same kind: its author put the link where it belongs.
     *
     * @var list<string>
     */
    public const array LINK_TAGS = ['unsubscribe_url', 'preferences_url', 'webversion_url'];

    /**
     * The tags of the site, the same in every email.
     *
     * @var list<string>
     */
    public const array SITE_TAGS = ['logo', 'logo_dark'];

    /**
     * A tag: {{ key }} or {{ key|fallback }}, spaces allowed around the parts.
     */
    private const string TAG = '\{\{\s*([A-Za-z_][A-Za-z0-9_.\-]*)\s*(?:\|([^{}]*?))?\s*\}\}';

    private const string TAG_PATTERN = '/'.self::TAG.'/u';

    /**
     * The same tag inside a link address, its braces URL-encoded by the Markdown parser or the editor.
     */
    private const string ENCODED_TAG_PATTERN = '/%7B%7B(.*?)%7D%7D/i';

    /**
     * @param  array<string, string>  $values  the value of each tag by key; empty strings count as missing
     * @param  bool  $showsMissingTags  whether a missing tag without a fallback shows as "[key]" (in the sample
     *                                  preview) instead of disappearing
     */
    public function __construct(private readonly array $values, private readonly bool $showsMissingTags = false) {}

    /**
     * The tags of a subscriber: the built-in ones and the custom attributes.
     */
    public static function forSubscriber(Subscriber $subscriber): self
    {
        $values = [];

        foreach ($subscriber->attributes ?? [] as $key => $value) {
            $values[(string) $key] = match (true) {
                is_null($value) => '',
                is_bool($value) => $value ? '1' : '0',
                is_scalar($value) => (string) $value,
                is_array($value) && array_is_list($value) => implode(', ', array_map(fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value)),
                default => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
            };
        }

        // The built-in tags win over custom attributes with the same key.
        return new self([
            ...$values,
            'first_name' => (string) $subscriber->first_name,
            'last_name' => (string) $subscriber->last_name,
            'name' => (string) $subscriber->fullName(),
            'email' => (string) $subscriber->email,
            ...self::siteValues(),
        ]);
    }

    /**
     * Made-up data for the preview of an email, where no subscriber is picked: the custom attributes show as their
     * "[key]" unless they have a fallback.
     */
    public static function sample(): self
    {
        return new self([
            'first_name' => 'Anna',
            'last_name' => 'Minta',
            'name' => 'Minta Anna',
            'email' => 'anna.minta@example.com',
            ...self::siteValues(),
        ], showsMissingTags: true);
    }

    /**
     * The values of the site's tags: the addresses of the logos (empty when none is uploaded).
     *
     * @return array<string, string>
     */
    public static function siteValues(): array
    {
        $values = [];

        foreach (LogoVariant::cases() as $variant) {
            $values[$variant->mergeTagKey()] = (string) Setting::logoUrl($variant);
        }

        return $values;
    }

    /**
     * Whether the text is nothing but the tag of a logo, e.g. "{{ logo }}" (the address of an image block may be one).
     */
    public static function isLogoTag(string $text): bool
    {
        return preg_match('/^\s*\{\{\s*(?:'.implode('|', self::SITE_TAGS).')\s*\}\}\s*$/', $text) === 1;
    }

    /**
     * The text with the site's tags replaced (e.g. the address of an image block shown in the editor).
     */
    public static function withSiteValues(string $text): string
    {
        return (new self(self::siteValues()))->inText($text);
    }

    /**
     * The tag of a key as it is written, e.g. "{{ city }}". Made here, as Blade would take the braces in a view for an
     * echo.
     */
    public static function tag(string $key): string
    {
        return '{'.'{ '.$key.' }'.'}';
    }

    /**
     * The same tags with further values, which win over the ones there are (e.g. the links of the recipient).
     *
     * @param  array<string, string>  $values
     */
    public function with(array $values): self
    {
        return new self([...$this->values, ...$values], $this->showsMissingTags);
    }

    /**
     * Markdown with the tags of its link addresses written without spaces: "[Shop](https://example.com/?e={{ email }})"
     * would not be a link for the Markdown parser, as an address cannot contain a space. A space in a fallback is
     * URL-encoded, and decoded again when the tag is replaced (see inHtml()).
     */
    public static function compactedInMarkdownLinks(string $markdown): string
    {
        return (string) preg_replace_callback(
            '~\]\(([^()]*?'.self::TAG.'[^()]*)\)~u',
            fn (array $link): string => ']('.preg_replace_callback(
                self::TAG_PATTERN,
                fn (array $tag): string => '{{'.$tag[1].(isset($tag[2]) && trim($tag[2]) !== '' ? '|'.str_replace(' ', '%20', trim($tag[2])) : '').'}}',
                $link[1],
            ).')',
            $markdown,
        );
    }

    /**
     * The keys of the tags in the text, each once, in the order of their first use.
     *
     * @return list<string>
     */
    public static function keysIn(string $text): array
    {
        preg_match_all(self::TAG_PATTERN, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Replace the tags of a plain text: the subject or the text part.
     */
    public function inText(string $text): string
    {
        return (string) preg_replace_callback(
            self::TAG_PATTERN,
            fn (array $match): string => $this->valueOf($match[1], $match[2] ?? null),
            $text,
        );
    }

    /**
     * Replace the tags of HTML. Inside a link or image address the value is URL-encoded, unless the tag is the whole
     * address (e.g. a website kept as an attribute, or {{ logo }}); everywhere else it is HTML-escaped. A fallback written into HTML may
     * carry HTML entities, which are decoded first.
     */
    public function inHtml(string $html): string
    {
        $html = (string) preg_replace_callback(
            '~(\b(?:href|src)\s*=\s*)(["\'])(.*?)\2~is',
            function (array $match): string {
                $address = (string) preg_replace_callback(
                    self::ENCODED_TAG_PATTERN,
                    fn (array $encoded): string => '{{'.rawurldecode($encoded[1]).'}}',
                    $match[3],
                );

                if (preg_match('/^\s*'.self::TAG.'\s*$/u', $address, $whole) === 1) {
                    return $match[1].$match[2].$this->escapedForHtml($this->htmlValueOf($whole[1], $whole[2] ?? null)).$match[2];
                }

                $address = (string) preg_replace_callback(
                    self::TAG_PATTERN,
                    fn (array $tag): string => rawurlencode($this->htmlValueOf($tag[1], $tag[2] ?? null)),
                    $address,
                );

                return $match[1].$match[2].$address.$match[2];
            },
            $html,
        );

        return (string) preg_replace_callback(
            self::TAG_PATTERN,
            fn (array $match): string => $this->escapedForHtml($this->htmlValueOf($match[1], $match[2] ?? null)),
            $html,
        );
    }

    /**
     * HTML-escape a value, its braces too: a subscriber's data that looks like a tag stays text.
     */
    private function escapedForHtml(string $value): string
    {
        return str_replace(['{', '}'], ['&#123;', '&#125;'], e($value));
    }

    /**
     * The value of a tag found in HTML, whose fallback may be HTML-escaped.
     */
    private function htmlValueOf(string $key, ?string $fallback): string
    {
        return $this->valueOf($key, is_null($fallback) ? null : html_entity_decode($fallback, ENT_QUOTES | ENT_HTML5));
    }

    private function valueOf(string $key, ?string $fallback): string
    {
        $value = trim($this->values[$key] ?? '');

        if ($value !== '') {
            return $value;
        }

        $fallback = trim((string) $fallback);

        if ($fallback !== '') {
            return $fallback;
        }

        return $this->showsMissingTags ? '['.$key.']' : '';
    }
}
