<?php

namespace App\Actions;

/**
 * Reads DNS records with the system resolver. A failed lookup gives no records. Tests swap it for a fake.
 */
class LookUpDnsRecords
{
    /**
     * The TXT records of the host, each joined into one string.
     *
     * @return list<string>
     */
    public function txt(string $host): array
    {
        $records = @dns_get_record($host, DNS_TXT);

        if (! is_array($records)) {
            return [];
        }

        $texts = [];

        foreach ($records as $record) {
            if (($record['type'] ?? null) !== 'TXT') {
                continue;
            }

            $texts[] = isset($record['entries']) && is_array($record['entries'])
                ? implode('', $record['entries'])
                : (string) ($record['txt'] ?? '');
        }

        return $texts;
    }

    /**
     * The host the CNAME record of the host points to, if it has one.
     */
    public function cname(string $host): ?string
    {
        $records = @dns_get_record($host, DNS_CNAME);

        foreach (is_array($records) ? $records : [] as $record) {
            if (($record['type'] ?? null) === 'CNAME' && ! empty($record['target'])) {
                return (string) $record['target'];
            }
        }

        return null;
    }

    /**
     * The IPv4 and IPv6 addresses the host points to (its A and AAAA records).
     *
     * @return list<string>
     */
    public function addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        $addresses = [];

        foreach (is_array($records) ? $records : [] as $record) {
            $address = match ($record['type'] ?? null) {
                'A' => $record['ip'] ?? null,
                'AAAA' => $record['ipv6'] ?? null,
                default => null,
            };

            if (is_string($address) && $address !== '') {
                $addresses[] = $address;
            }
        }

        return array_values(array_unique($addresses));
    }
}
