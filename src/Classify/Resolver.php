<?php

namespace Elcreator\aAnalytics\Classify;

/**
 * DNS lookups for bot verification. Bind another implementation as `aanalytics.resolver` (a
 * resolver with timeouts, a DoH client) or pass one to {@see Verification}; tests never touch DNS.
 */
interface Resolver
{
    public const BINDING = 'aanalytics.resolver';

    /** The PTR host of an IP; '' when there is definitely none, null when the lookup failed (retry later). */
    public function reverse(string $ip): ?string;

    /**
     * @return list<string>|null the host's A and AAAA addresses; null when the lookup failed
     */
    public function forward(string $host): ?array;
}
