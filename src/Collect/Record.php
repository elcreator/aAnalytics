<?php

namespace Elcreator\aAnalytics\Collect;

/**
 * One buffered row on its way to a raw table. While the request runs it may hold the client IP
 * and user agent, in memory only: {@see Buffer::flush()} turns them into the visitor hash and
 * drops them before any {@see Writer} sees the record.
 */
final class Record
{
    /** A server-side hit (document request or 404): no beacon id, no claim, no session. */
    public const SERVER = 'sv';

    public const TABLES = [
        self::SERVER => 'aa_hits',
        BeaconPayload::PAGEVIEW => 'aa_hits',
        BeaconPayload::ENGAGEMENT => 'aa_hits',
        BeaconPayload::EVENT => 'aa_events',
        BeaconPayload::VITAL => 'aa_vitals',
    ];

    /**
     * @param string $kind a {@see BeaconPayload} kind or {@see self::SERVER}
     * @param string $beacon the item's beacon id (idempotency key); empty for server hits
     * @param string $ts `Y-m-d H:i:s` in the PHP default timezone
     * @param array<string, mixed> $row table columns, without visitor and session
     * @param string|null $target engagement only: the pageview beacon id to update
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $beacon,
        public readonly string $siteKey,
        public readonly string $ts,
        public readonly array $row,
        public readonly ?string $target = null,
        public ?string $ip = null,
        public ?string $userAgent = null,
        public ?string $visitor = null,
    ) {
    }

    public function table(): string
    {
        return self::TABLES[$this->kind];
    }

    public function wantsVisitor(): bool
    {
        return $this->ip !== null;
    }
}
