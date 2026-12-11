<?php

namespace Elcreator\aAnalytics\Support;

use Carbon\Carbon;
use DateTimeInterface;

/**
 * Sessions: 30 minutes of inactivity per visitor hash. A hit without a visitor hash (DNT/GPC in
 * aggregate mode) gets no session at all, so it can never be stitched to anything. Because the
 * hash changes with the daily salt, every session also ends at midnight.
 */
final class Sessions
{
    public const TIMEOUT = 1800;

    public const BINDING = 'aanalytics.sessions';

    /**
     * @param array{doc_id?: int, path?: string, channel?: string, country?: string, device?: string, is_bot?: bool} $hit
     * @return array{id: string, new: bool}|null null when there is no visitor hash
     */
    public static function touch(?string $visitor, ?string $siteKey = null, ?DateTimeInterface $at = null, array $hit = []): ?array
    {
        if ($visitor === null || $visitor === '') {
            return null;
        }

        return self::store()->touch(
            SiteKey::normalise($siteKey ?? SiteKey::current()),
            $visitor,
            $at ?? Carbon::now(),
            self::TIMEOUT,
            $hit,
        );
    }

    /** The visitor's open session (read-only), for events; null without a hash or a session. */
    public static function find(?string $visitor, ?string $siteKey = null, ?DateTimeInterface $at = null): ?string
    {
        if ($visitor === null || $visitor === '') {
            return null;
        }

        return self::store()->find(SiteKey::normalise($siteKey ?? SiteKey::current()), $visitor, $at ?? Carbon::now(), self::TIMEOUT);
    }

    public static function purge(?DateTimeInterface $now = null): int
    {
        return self::store()->purge($now ?? Carbon::now(), self::TIMEOUT);
    }

    /** The bound store (Redis, later) when there is a valid one, else the database. */
    public static function store(): SessionStore
    {
        try {
            if (function_exists('app') && app()->bound(self::BINDING)) {
                $store = app(self::BINDING);

                if ($store instanceof SessionStore) {
                    return $store;
                }
            }
        } catch (\Throwable) {
            // A broken binding falls back to the table.
        }

        return new DbSessionStore();
    }
}
