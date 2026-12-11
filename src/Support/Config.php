<?php

namespace Elcreator\aAnalytics\Support;

/**
 * Typed access to `cms.settings.aAnalytics`. Every reader normalises its value, so a typo in a
 * site's override falls back to the safe default instead of reaching the collector.
 */
final class Config
{
    public const KEY = 'cms.settings.aAnalytics';

    public const PRIVACY_POLICIES = ['aggregate', 'drop', 'ignore'];

    public const SECURITY_MODES = ['observe', 'suggest', 'respond'];

    public const QUEUE_DRIVERS = ['auto', 'system', 'stask'];

    public static function get(string $key, $default = null)
    {
        try {
            return config(self::KEY . '.' . $key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    public static function isEnabled(): bool
    {
        return (bool) static::get('enable', true);
    }

    public static function collectorPath(): string
    {
        return static::path((string) static::get('collector_path', '/_e'), '/_e');
    }

    public static function scriptPath(): string
    {
        return static::path((string) static::get('script_path', '/assets/e.js'), '/assets/e.js');
    }

    public static function rawRetentionDays(): int
    {
        return max(1, (int) static::get('retention.raw_days', 60));
    }

    public static function securityRetentionDays(): int
    {
        return max(1, (int) static::get('retention.security_days', 14));
    }

    /** `dnt` or `gpc` => aggregate | drop | ignore. */
    public static function privacyPolicy(string $signal): string
    {
        $policy = strtolower(trim((string) static::get('privacy.' . $signal, 'aggregate')));

        return in_array($policy, self::PRIVACY_POLICIES, true) ? $policy : 'aggregate';
    }

    /** @return list<string> lower-cased query parameter names whose values are never stored */
    public static function redactList(): array
    {
        $names = array_map(static fn ($name) => strtolower(trim((string) $name)), (array) static::get('privacy.redact', []));

        return array_values(array_unique(array_filter($names, static fn (string $name) => $name !== '')));
    }

    public static function trustCloudflareRanges(): bool
    {
        return (bool) static::get('ip.cloudflare', true);
    }

    /** @return list<string> proxy IPs or CIDRs; anything that is neither is dropped */
    public static function trustedProxies(): array
    {
        $valid = [];

        foreach ((array) static::get('ip.trusted_proxies', []) as $entry) {
            $entry = trim((string) $entry);

            if ($entry !== '' && Ip::isValidRange($entry)) {
                $valid[] = $entry;
            }
        }

        return array_values(array_unique($valid));
    }

    public static function cookiesEnabled(): bool
    {
        return (bool) static::get('privacy.cookies', false);
    }

    /** Unknown values mean observe: an automatic response is never the result of a typo. */
    public static function securityMode(): string
    {
        $mode = strtolower(trim((string) static::get('security.mode', 'observe')));

        return in_array($mode, self::SECURITY_MODES, true) ? $mode : 'observe';
    }

    public static function queueDriver(): string
    {
        $driver = strtolower(trim((string) static::get('queue.driver', 'auto')));

        return in_array($driver, self::QUEUE_DRIVERS, true) ? $driver : 'auto';
    }

    /** A site-relative path: one leading slash, no trailing slash, no scheme or host. */
    private static function path(string $value, string $default): string
    {
        $value = trim(str_replace('\\', '/', $value));

        if ($value === '' || str_contains($value, '://') || str_starts_with($value, '//')) {
            return $default;
        }

        $value = '/' . trim($value, '/');

        return $value === '/' ? $default : $value;
    }
}
