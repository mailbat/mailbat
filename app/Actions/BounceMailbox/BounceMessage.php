<?php

namespace App\Actions\BounceMailbox;

use App\Enums\BounceProvider;
use App\Enums\BounceType;

/**
 * What a message in the bounce mailbox reports, read in this order:
 *
 * 1. A spam complaint in the Abuse Reporting Format (RFC 5965, message/feedback-report), the way mailbox providers'
 *    feedback loops send them: the recipient is the Original-Rcpt-To field, or the To of the attached message.
 * 2. A delivery status notification (RFC 3464, message/delivery-status): every recipient whose Action is "failed" is a
 *    bounce, hard for a 5.x.x status and soft for a 4.x.x one. A full mailbox (5.2.2) counts as soft, as it may be
 *    emptied. "delayed" warnings are not bounces: the server is still trying.
 * 3. An older, non-standard bounce of a mail server (Exim, qmail and the like), recognized by its sender or subject:
 *    the recipients of its X-Failed-Recipients header, or the "<address>:" lines of a qmail failure notice.
 *
 * Any other message (a reply, an auto-reply, spam) reports nothing.
 *
 * @phpstan-import-type BounceNotification from BounceProvider
 */
class BounceMessage
{
    /**
     * The sender local parts and subjects that mark a non-standard bounce.
     */
    private const string BOUNCE_SENDER_PATTERN = '/^(mailer-daemon|postmaster|mail-daemon|mailerdaemon)@/i';

    private const string BOUNCE_SUBJECT_PATTERN = '/undeliver|delivery (status notification|failure|has failed)|mail delivery (failed|failure|system)|returned mail|failure notice|could not be delivered|kézbesíthetetlen|nem kézbesíthető/i';

    /**
     * The bounces and complaints the raw message reports.
     *
     * @return list<BounceNotification>
     */
    public static function notificationsIn(string $raw): array
    {
        $message = MimePart::parse($raw);
        $messageId = trim((string) $message->header('Message-ID'), '<> ') ?: sha1($raw);
        $occurredAt = BounceProvider::dateOf($message->header('Date'));

        $found = self::complaintsIn($message) ?: self::deliveryFailuresIn($message) ?: self::legacyBouncesIn($message);
        $notifications = [];

        foreach ($found as [$email, $type, $reason]) {
            $email = mb_strtolower(trim($email));

            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }

            $notifications[$email] = BounceProvider::notification($email, $type, $reason, $messageId.':'.$email, $occurredAt);
        }

        return array_values($notifications);
    }

    /**
     * @return list<array{string, BounceType, string|null}>
     */
    private static function complaintsIn(MimePart $message): array
    {
        $report = self::firstPartOfType($message, 'message/feedback-report');

        if (is_null($report)) {
            return [];
        }

        $fields = array_merge(...$report->fieldGroups() ?: [[]]);
        $feedbackType = $fields['feedback-type'] ?? 'abuse';
        $recipient = self::addressIn($fields['original-rcpt-to'] ?? null);

        if (is_null($recipient)) {
            $original = self::firstPartOfType($message, 'message/rfc822') ?? self::firstPartOfType($message, 'text/rfc822-headers');
            $originalHeaders = is_null($original) ? null : ($original->parts[0] ?? MimePart::parse($original->body));
            $recipient = self::addressIn($originalHeaders?->header('To'));
        }

        return is_null($recipient) ? [] : [[$recipient, BounceType::Complaint, 'Feedback-Type: '.$feedbackType]];
    }

    /**
     * @return list<array{string, BounceType, string|null}>
     */
    private static function deliveryFailuresIn(MimePart $message): array
    {
        $report = self::firstPartOfType($message, 'message/delivery-status');

        if (is_null($report)) {
            return [];
        }

        $failures = [];

        foreach ($report->fieldGroups() as $fields) {
            if (strtolower(trim($fields['action'] ?? '')) !== 'failed') {
                continue;
            }

            $recipient = self::addressIn($fields['final-recipient'] ?? $fields['original-recipient'] ?? null);

            if (is_null($recipient)) {
                continue;
            }

            $status = preg_match('/\b([245])\.\d{1,3}\.\d{1,3}\b/', $fields['status'] ?? '', $match) === 1 ? $match[0] : '';
            $failures[] = [$recipient, self::typeOfStatus($status), $fields['diagnostic-code'] ?? ($status !== '' ? 'Status: '.$status : null)];
        }

        return $failures;
    }

    /**
     * @return list<array{string, BounceType, string|null}>
     */
    private static function legacyBouncesIn(MimePart $message): array
    {
        $sender = self::addressIn($message->header('From')) ?? '';

        if (preg_match(self::BOUNCE_SENDER_PATTERN, $sender) !== 1 && preg_match(self::BOUNCE_SUBJECT_PATTERN, (string) $message->header('Subject')) !== 1) {
            return [];
        }

        $text = self::textOf($message);
        $status = preg_match('/\b([245])\.\d{1,3}\.\d{1,3}\b/', $text, $match) === 1 ? $match[0] : '';
        $type = $status !== '' ? self::typeOfStatus($status) : (preg_match('/\b4\d\d[ -]/', $text) === 1 && preg_match('/\b5\d\d[ -]/', $text) !== 1 ? BounceType::Soft : BounceType::Hard);
        $reason = self::reasonIn($text);
        $recipients = [];

        foreach ($message->headers['x-failed-recipients'] ?? [] as $value) {
            foreach (explode(',', $value) as $address) {
                $recipients[] = trim($address);
            }
        }

        if ($recipients === [] && preg_match_all('/^<([^<>\s]+@[^<>\s]+)>:\s*$/m', $text, $matches) > 0) {
            $recipients = $matches[1];
        }

        return array_map(fn (string $recipient): array => [$recipient, $type, $reason], $recipients);
    }

    /**
     * Hard for a permanent failure, soft for a temporary one and for a full mailbox.
     */
    private static function typeOfStatus(string $status): BounceType
    {
        return str_starts_with($status, '4') || $status === '5.2.2' ? BounceType::Soft : BounceType::Hard;
    }

    private static function firstPartOfType(MimePart $message, string $contentType): ?MimePart
    {
        foreach ($message->allParts() as $part) {
            if ($part->contentType() === $contentType) {
                return $part;
            }
        }

        return null;
    }

    /**
     * The text of the message: its plain text parts, or its body when it has no parts.
     */
    private static function textOf(MimePart $message): string
    {
        $texts = [];

        foreach ($message->allParts() as $part) {
            if ($part->parts === [] && $part->contentType() === 'text/plain') {
                $texts[] = $part->body;
            }
        }

        return str_replace("\r\n", "\n", implode("\n", $texts));
    }

    /**
     * The first line of the text that looks like the server's answer, e.g. "550 5.1.1 User unknown".
     */
    private static function reasonIn(string $text): ?string
    {
        return preg_match('/^.*\b[45]\d\d[ -][^\n]*$/m', $text, $match) === 1 ? trim($match[0]) : null;
    }

    /**
     * The address in a field such as "rfc822; anna@example.com" or "Anna <anna@example.com>".
     */
    private static function addressIn(?string $value): ?string
    {
        if (is_null($value)) {
            return null;
        }

        $value = trim(str_contains($value, ';') ? substr($value, strrpos($value, ';') + 1) : $value);

        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $value, $match) === 1) {
            return $match[1];
        }

        return preg_match('/[^\s<>"]+@[^\s<>"]+/', $value, $match) === 1 ? trim($match[0], '.,') : null;
    }
}
