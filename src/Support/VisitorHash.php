<?php

namespace Elcreator\aAnalytics\Support;

use DateTimeInterface;

/**
 * `visitor = trunc64(sha256(salt_day ‖ site_key ‖ ip ‖ ua))`, as 8 raw bytes for the BINARY(8)
 * columns. The salt is random and deleted the next day, so the hash identifies a visitor for one
 * day on one site and cannot be turned back into an IP.
 */
final class VisitorHash
{
    public const BYTES = 8;

    public static function make(string $ip, string $userAgent, ?string $siteKey = null, ?DateTimeInterface $now = null): string
    {
        $site = SiteKey::normalise($siteKey ?? SiteKey::current());
        $normalised = Ip::normalise($ip);
        $address = $normalised !== null ? inet_pton($normalised) : $ip;

        // Length prefixes keep the fields apart: ("ab", "c") never hashes like ("a", "bc").
        $data = Salt::current($now)
            . pack('n', strlen($site)) . $site
            . pack('n', strlen($address)) . $address
            . $userAgent;

        return substr(hash('sha256', $data, true), 0, self::BYTES);
    }

    public static function hex(string $hash): string
    {
        return bin2hex($hash);
    }
}
