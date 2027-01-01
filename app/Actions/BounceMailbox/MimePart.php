<?php

namespace App\Actions\BounceMailbox;

/**
 * A raw email message or one of its MIME parts (RFC 2045–2046), read only as far as the bounce processing needs: the
 * headers, the decoded body, and the parts of a multipart body. An attached message (message/rfc822) is read as a
 * part of its own too.
 */
class MimePart
{
    /**
     * How deep nested parts are read; a message nested deeper is treated as text.
     */
    private const int MAX_DEPTH = 5;

    /**
     * @param  array<string, list<string>>  $headers  The unfolded header values by their lowercase name.
     * @param  list<MimePart>  $parts
     */
    private function __construct(
        public readonly array $headers,
        public readonly string $body,
        public readonly array $parts,
    ) {}

    public static function parse(string $raw, int $depth = 0): self
    {
        $raw = str_replace("\r\n", "\n", $raw);
        [$headerText, $body] = str_contains($raw, "\n\n") ? explode("\n\n", $raw, 2) : [$raw, ''];

        $headers = self::parseHeaders($headerText);
        $contentType = self::contentTypeIn($headers);
        $parts = [];

        if ($depth < self::MAX_DEPTH && str_starts_with($contentType, 'multipart/')) {
            $boundary = self::parameterIn($headers['content-type'][0] ?? '', 'boundary');

            if (! is_null($boundary)) {
                foreach (self::split($body, $boundary) as $partText) {
                    $parts[] = self::parse($partText, $depth + 1);
                }
            }
        } elseif ($depth < self::MAX_DEPTH && $contentType === 'message/rfc822') {
            $parts[] = self::parse(self::decode($body, $headers), $depth + 1);
        }

        return new self($headers, self::decode($body, $headers), $parts);
    }

    /**
     * The first value of a header, decoded from its encoded words.
     */
    public function header(string $name): ?string
    {
        $value = $this->headers[strtolower($name)][0] ?? null;

        if (is_null($value)) {
            return null;
        }

        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return trim($decoded === false ? $value : $decoded);
    }

    /**
     * The media type, in lower case, e.g. "multipart/report"; text/plain when there is none.
     */
    public function contentType(): string
    {
        return self::contentTypeIn($this->headers);
    }

    public function contentTypeParameter(string $name): ?string
    {
        return self::parameterIn($this->headers['content-type'][0] ?? '', $name);
    }

    /**
     * This part and every part inside it, depth first.
     *
     * @return list<MimePart>
     */
    public function allParts(): array
    {
        $allParts = [$this];

        foreach ($this->parts as $part) {
            array_push($allParts, ...$part->allParts());
        }

        return $allParts;
    }

    /**
     * The field groups of a message/delivery-status or message/feedback-report body: blank-line separated blocks of
     * header-like fields, each by lowercase name.
     *
     * @return list<array<string, string>>
     */
    public function fieldGroups(): array
    {
        $groups = [];

        foreach (preg_split('/\n\s*\n/', trim(str_replace("\r\n", "\n", $this->body))) ?: [] as $block) {
            $fields = [];

            foreach (self::parseHeaders($block) as $name => $values) {
                $fields[$name] = $values[0];
            }

            if ($fields !== []) {
                $groups[] = $fields;
            }
        }

        return $groups;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function parseHeaders(string $headerText): array
    {
        $headers = [];
        $unfolded = preg_replace('/\n[ \t]+/', ' ', $headerText) ?? $headerText;

        foreach (explode("\n", $unfolded) as $line) {
            if (preg_match('/^([!-9;-~]+):\s*(.*)$/', $line, $match) === 1) {
                $headers[strtolower($match[1])][] = trim($match[2]);
            }
        }

        return $headers;
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    private static function contentTypeIn(array $headers): string
    {
        $contentType = strtolower(trim(explode(';', $headers['content-type'][0] ?? '')[0]));

        return $contentType === '' ? 'text/plain' : $contentType;
    }

    private static function parameterIn(string $headerValue, string $name): ?string
    {
        $pattern = '/;\s*'.preg_quote($name, '/').'\s*=\s*(?:"([^"]*)"|([^\s;]+))/i';

        if (preg_match($pattern, $headerValue, $match) !== 1) {
            return null;
        }

        return ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? null);
    }

    /**
     * The parts of a multipart body, between its boundary lines.
     *
     * @return list<string>
     */
    private static function split(string $body, string $boundary): array
    {
        $parts = [];
        $current = null;

        foreach (explode("\n", $body) as $line) {
            $trimmed = rtrim($line);

            if ($trimmed === '--'.$boundary.'--') {
                break;
            }

            if ($trimmed === '--'.$boundary) {
                if (! is_null($current)) {
                    $parts[] = implode("\n", $current);
                }

                $current = [];

                continue;
            }

            if (! is_null($current)) {
                $current[] = $line;
            }
        }

        if (! is_null($current)) {
            $parts[] = implode("\n", $current);
        }

        return $parts;
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    private static function decode(string $body, array $headers): string
    {
        return match (strtolower(trim($headers['content-transfer-encoding'][0] ?? ''))) {
            'base64' => (string) base64_decode((string) preg_replace('/\s+/', '', $body)),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }
}
