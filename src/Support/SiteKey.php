<?php

namespace Elcreator\aAnalytics\Support;

/**
 * Which site a hit belongs to. sMultisite, when installed and switched on, sets the `site_key`
 * config per domain early in the request; otherwise every hit is `default`.
 */
final class SiteKey
{
    public const DEFAULT = 'default';

    public const MAX_LENGTH = 64;

    private const MULTISITE = 'Seiger\sMultisite\Models\sMultisite';

    public static function current(): string
    {
        try {
            if (!class_exists(self::MULTISITE) || !(bool) evo()->getConfig('check_sMultisite', false)) {
                return self::DEFAULT;
            }

            return self::normalise((string) evo()->getConfig('site_key', self::DEFAULT));
        } catch (\Throwable) {
            return self::DEFAULT;
        }
    }

    /** Letters, digits, `_`, `.` and `-`, at most 64 characters; anything left empty is `default`. */
    public static function normalise(?string $key): string
    {
        $key = substr((string) preg_replace('/[^A-Za-z0-9_.\-]/', '', trim((string) $key)), 0, self::MAX_LENGTH);

        return $key === '' ? self::DEFAULT : $key;
    }
}
