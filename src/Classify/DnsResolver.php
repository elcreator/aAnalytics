<?php

namespace Elcreator\aAnalytics\Classify;

/**
 * The system resolver (`dns_get_record`). Runs only in `aa:verify-bots`, never
 * in a request: these calls block for as long as the system resolver waits.
 */
final class DnsResolver implements Resolver
{
    /**
     * PTR through `dns_get_record()`, not `gethostbyaddr()`: the latter answers the IP itself on
     * a timeout as well as on "no record", and a resolver outage must never read as a failed
     * check. `dns_get_record()` gives `[]` for NXDOMAIN / no data and false for other errors.
     */
    public function reverse(string $ip): ?string
    {
        $name = self::arpa($ip);

        if ($name === null) {
            return null;
        }

        $records = @dns_get_record($name, DNS_PTR);

        if ($records === false) {
            return null;
        }

        foreach ($records as $record) {
            if (is_string($record['target'] ?? null) && $record['target'] !== '') {
                return strtolower(rtrim($record['target'], '.'));
            }
        }

        return '';
    }

    /** The reverse-lookup name: `4.3.2.1.in-addr.arpa`, or the nibble form under `ip6.arpa`. */
    public static function arpa(string $ip): ?string
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return null;
        }

        if (strlen($packed) === 4) {
            return implode('.', array_reverse(array_map('ord', str_split($packed)))) . '.in-addr.arpa';
        }

        return implode('.', array_reverse(str_split(bin2hex($packed)))) . '.ip6.arpa';
    }

    public function forward(string $host): ?array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if ($records === false) {
            return null;
        }

        $ips = [];

        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($ip)) {
                $ips[] = $ip;
            }
        }

        return $ips;
    }
}
