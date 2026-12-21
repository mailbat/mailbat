<?php

namespace App\Actions;

use App\Enums\DnsCheckStatus;
use Carbon\CarbonInterface;

/**
 * Checks the SPF, DKIM and DMARC records of the domain the mail is sent from, which the big mailbox providers
 * (Gmail, Yahoo, Outlook) require from bulk senders.
 *
 * DKIM keys are published under a selector the mail provider chooses. Without one given, the selectors the common
 * providers use are tried (their TXT records only: the resolver follows a CNAME to the provider's key by itself).
 *
 * A slow resolver can make every lookup wait for seconds, so no lookup is started after TIME_LIMIT_SECONDS: the records
 * left are reported as not checked.
 *
 * @phpstan-type RecordCheck array{status: string, record: string|null, message: string}
 */
class CheckSenderDomain
{
    /**
     * The selectors tried when none is given.
     *
     * @var list<string>
     */
    public const array COMMON_DKIM_SELECTORS = ['default', 's1', 's2', 'k1', 'selector1', 'selector2', 'google', 'dkim', 'mail'];

    /**
     * No lookup is started once the check has run for this long.
     */
    public const int TIME_LIMIT_SECONDS = 8;

    /**
     * When the time of the check is up.
     */
    private CarbonInterface $deadline;

    public function __construct(private LookUpDnsRecords $dns) {}

    /**
     * @return array{domain: string, spf: RecordCheck, dkim: RecordCheck, dmarc: RecordCheck}
     */
    public function __invoke(string $domain, ?string $dkimSelector = null): array
    {
        $domain = mb_strtolower(trim($domain, " \t\n\r\0\x0B."));
        $this->deadline = now()->addSeconds(self::TIME_LIMIT_SECONDS);

        return [
            'domain' => $domain,
            'spf' => $this->checkSpf($domain),
            'dkim' => $this->checkDkim($domain, $dkimSelector),
            'dmarc' => $this->checkDmarc($domain),
        ];
    }

    /**
     * @return RecordCheck
     */
    private function checkSpf(string $domain): array
    {
        if ($this->isTimeUp()) {
            return $this->result(DnsCheckStatus::Warning, null, 'timed_out');
        }

        $records = $this->recordsStartingWith($this->dns->txt($domain), 'v=spf1');

        return match (true) {
            $records === [] => $this->result(DnsCheckStatus::Missing, null, 'spf.missing'),
            count($records) > 1 => $this->result(DnsCheckStatus::Warning, implode("\n", $records), 'spf.multiple'),
            preg_match('/(^|\s)\+all\b/i', $records[0]) === 1 => $this->result(DnsCheckStatus::Warning, $records[0], 'spf.allows_everyone'),
            default => $this->result(DnsCheckStatus::Ok, $records[0], 'spf.ok'),
        };
    }

    /**
     * @return RecordCheck
     */
    private function checkDkim(string $domain, ?string $selector): array
    {
        $selector = trim((string) $selector);
        $selectors = $selector === '' ? self::COMMON_DKIM_SELECTORS : [$selector];

        foreach ($selectors as $candidate) {
            if ($this->isTimeUp()) {
                return $this->result(DnsCheckStatus::Warning, null, 'timed_out');
            }

            $host = "{$candidate}._domainkey.{$domain}";
            $keys = array_values(array_filter($this->dns->txt($host), fn (string $record): bool => preg_match('/(^|;)\s*p=/i', $record) === 1));

            if ($keys !== []) {
                // An empty key ("p=") means the key was revoked.
                return preg_match('/(^|;)\s*p=\s*(;|$)/i', $keys[0]) === 1
                    ? $this->result(DnsCheckStatus::Warning, $keys[0], 'dkim.revoked', ['selector' => $candidate])
                    : $this->result(DnsCheckStatus::Ok, $keys[0], 'dkim.ok', ['selector' => $candidate]);
            }

            $target = $selector === '' ? null : $this->dns->cname($host);

            if (! is_null($target)) {
                return $this->result(DnsCheckStatus::Ok, "{$host} CNAME {$target}", 'dkim.cname', ['selector' => $candidate]);
            }
        }

        return $selector === ''
            ? $this->result(DnsCheckStatus::Warning, null, 'dkim.not_found_common')
            : $this->result(DnsCheckStatus::Missing, null, 'dkim.missing', ['selector' => $selector]);
    }

    /**
     * @return RecordCheck
     */
    private function checkDmarc(string $domain): array
    {
        if ($this->isTimeUp()) {
            return $this->result(DnsCheckStatus::Warning, null, 'timed_out');
        }

        $records = $this->recordsStartingWith($this->dns->txt("_dmarc.{$domain}"), 'v=DMARC1');

        if ($records === []) {
            return $this->result(DnsCheckStatus::Missing, null, 'dmarc.missing');
        }

        if (count($records) > 1) {
            return $this->result(DnsCheckStatus::Warning, implode("\n", $records), 'dmarc.multiple');
        }

        preg_match('/(^|;)\s*p\s*=\s*(none|quarantine|reject)\s*(;|$)/i', $records[0], $matches);
        $policy = mb_strtolower($matches[2] ?? '');

        return match ($policy) {
            '' => $this->result(DnsCheckStatus::Warning, $records[0], 'dmarc.no_policy'),
            'none' => $this->result(DnsCheckStatus::Ok, $records[0], 'dmarc.monitoring'),
            default => $this->result(DnsCheckStatus::Ok, $records[0], 'dmarc.ok', ['policy' => $policy]),
        };
    }

    private function isTimeUp(): bool
    {
        return now()->greaterThanOrEqualTo($this->deadline);
    }

    /**
     * @param  list<string>  $records
     * @return list<string>
     */
    private function recordsStartingWith(array $records, string $version): array
    {
        return array_values(array_filter(
            array_map('trim', $records),
            fn (string $record): bool => preg_match('/^'.preg_quote($version, '/').'(\s|;|$)/i', $record) === 1,
        ));
    }

    /**
     * @param  array<string, string>  $replace
     * @return RecordCheck
     */
    private function result(DnsCheckStatus $status, ?string $record, string $messageKey, array $replace = []): array
    {
        $messageKey = $messageKey === 'timed_out' ? $messageKey : 'checks.'.$messageKey;

        return ['status' => $status->value, 'record' => $record, 'message' => __('sender_domain.'.$messageKey, $replace)];
    }
}
