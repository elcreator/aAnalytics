<?php

namespace Elcreator\aAnalytics\Support;

use DateTimeInterface;

/**
 * A small TTL store of live sessions: `aa_sessions_live` by default ({@see DbSessionStore}); a
 * Redis implementation binds itself as `aanalytics.sessions`.
 */
interface SessionStore
{
    /**
     * Extend the visitor's session if it saw a hit within `$timeout` seconds of `$at`, else start
     * a new one.
     *
     * @param string $visitor 8 raw bytes from {@see VisitorHash}
     * @param array{doc_id?: int, path?: string, channel?: string, country?: string, device?: string, is_bot?: bool} $hit
     * @return array{id: string, new: bool} `id` is 8 raw bytes
     */
    public function touch(string $siteKey, string $visitor, DateTimeInterface $at, int $timeout, array $hit = []): array;

    /**
     * The visitor's open session at `$at` (a hit within `$timeout` seconds before it), without
     * extending it: events join the session of the pageview that came before them.
     *
     * @return string|null 8 raw bytes
     */
    public function find(string $siteKey, string $visitor, DateTimeInterface $at, int $timeout): ?string;

    /** Forget sessions idle for longer than `$timeout` seconds; returns how many went. */
    public function purge(DateTimeInterface $now, int $timeout): int;
}
