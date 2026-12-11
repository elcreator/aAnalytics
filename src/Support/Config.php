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

    public static function collectorMaxBytes(): int
    {
        return max(512, min(65536, (int) static::get('collector.max_bytes', 8192)));
    }

    public static function collectorMaxItems(): int
    {
        return max(1, min(50, (int) static::get('collector.max_items', 20)));
    }

    /** Beacons per minute per client IP; 0 means unlimited. */
    public static function collectorRateLimit(): int
    {
        return max(0, (int) static::get('collector.rate_limit', 120));
    }

    /** @return list<string> lower-cased host names (no scheme, no port) allowed to send beacons */
    public static function collectorHosts(): array
    {
        $hosts = [];

        foreach ((array) static::get('collector.hosts', []) as $host) {
            $host = strtolower(trim((string) $host));

            if (str_contains($host, '://')) {
                $host = (string) parse_url($host, PHP_URL_HOST);
            }

            $host = preg_replace('/:\d+$/', '', $host);

            if ($host !== '' && $host !== null) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    public static function collectorRequiresOrigin(): bool
    {
        return (bool) static::get('collector.require_origin', true);
    }

    public static function beaconInject(): bool
    {
        return (bool) static::get('beacon.inject', true);
    }

    public static function beaconSkipManagers(): bool
    {
        return (bool) static::get('beacon.skip_managers', true);
    }

    public static function beaconSpa(): bool
    {
        return (bool) static::get('beacon.spa', false);
    }

    public static function serverHitsEnabled(): bool
    {
        return (bool) static::get('server_hits.enable', true);
    }

    /** Share of document requests recorded as server hits, clamped to 0..1. */
    public static function serverHitSample(): float
    {
        $value = static::get('server_hits.sample', 1.0);

        return is_numeric($value) ? max(0.0, min(1.0, (float) $value)) : 1.0;
    }

    public static function notFoundEnabled(): bool
    {
        return (bool) static::get('not_found', true);
    }

    public static function geoipDatabase(): string
    {
        return trim((string) static::get('geoip.database', ''));
    }

    /** Most pageviews a bounced session may have (at least 1). */
    public static function bouncePageviews(): int
    {
        return max(1, min(100, (int) static::get('reports.bounce_pageviews', 1)));
    }

    /** Engaged time a bounced session stays under, in ms; 0 means pageviews alone decide. */
    public static function bounceEngagedMs(): int
    {
        $seconds = static::get('reports.bounce_engaged_s', 10);

        return is_numeric($seconds) ? max(0, (int) round(1000 * (float) $seconds)) : 10000;
    }

    /** Default TV name of the content report, empty when none. */
    public static function reportTv(): string
    {
        return trim((string) static::get('reports.tv', ''));
    }

    /** File extensions whose link clicks e.js reports as `download` (lower case, no dot). */
    public const DOWNLOAD_EXTENSIONS = ['pdf', 'zip', 'rar', '7z', 'gz', 'tgz', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'csv', 'txt', 'epub', 'mp3', 'mp4', 'dmg', 'exe', 'msi', 'apk', 'iso'];

    /** @return list<string> download extensions; a missing or invalid list keeps the defaults, an empty one turns downloads off */
    public static function downloadExtensions(): array
    {
        $value = static::get('events.downloads');

        if (!is_array($value)) {
            return self::DOWNLOAD_EXTENSIONS;
        }

        $out = [];

        foreach ($value as $ext) {
            $ext = strtolower(ltrim(trim((string) $ext), '.'));

            if (preg_match('/^[a-z0-9]{1,10}$/', $ext) === 1) {
                $out[] = $ext;
            }
        }

        return array_values(array_unique($out));
    }

    /** Outbound links, `mailto:`/`tel:` and `data-aa-form` submits as automatic events. */
    public static function autoEvents(): bool
    {
        return (bool) static::get('events.auto', true);
    }

    /** Seconds within which repeated downloads of one file by one visitor count once (0 = every click). */
    public static function downloadWindow(): int
    {
        return max(0, min(86400, (int) static::get('events.download_window', 1800)));
    }

    /** Downloads of one file by one visitor inside the window that raise a signal; 0 turns it off. */
    public static function downloadSignal(): int
    {
        return max(0, (int) static::get('events.download_signal', 5));
    }

    /** Print the `aa()` queue stub (an inline script) before the e.js tag. */
    public static function beaconStub(): bool
    {
        return (bool) static::get('beacon.stub', true);
    }

    /** Claimed crawlers are checked by reverse DNS (`aa:verify-bots`). */
    public static function botVerify(): bool
    {
        return (bool) static::get('bots.verify', true);
    }

    /** Days a verification result is reused for the same IP before it is checked again. */
    public static function botVerifyDays(): int
    {
        return max(1, min(60, (int) static::get('bots.verify_days', 7)));
    }

    /** IPs looked up per `aa:verify-bots` run (each costs two DNS queries). */
    public static function botVerifyLimit(): int
    {
        return max(1, (int) static::get('bots.verify_limit', 100));
    }

    /** Seconds around a server hit in which a beacon of the same visitor must arrive, else `no-js`. */
    public static function noJsWindow(): int
    {
        return max(60, min(86400, (int) static::get('bots.nojs_window', 1800)));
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

    /** Detector thresholds and windows: each key falls back to its default on its own (the merge is shallow). */
    public const SECURITY_THRESHOLDS = [
        'not_found_window' => 600,
        'not_found_count' => 20,
        'not_found_ratio' => 0.5,
        'login_window' => 900,
        'login_ip' => 10,
        'login_users_per_ip' => 5,
        'login_ips_per_user' => 5,
        'login_success_after' => 5,
        'code_window' => 900,
        'code_count' => 5,
    ];

    public const SECURITY_RATE = ['hits' => 120, 'paths' => 60, 'sequential' => 20];

    public static function securitySensors(): bool
    {
        return (bool) static::get('security.sensors', true);
    }

    public static function securityLoginPipe(): bool
    {
        return (bool) static::get('security.login_pipe', true);
    }

    /** A positive threshold or window; a non-positive or missing value is the default. */
    public static function securityThreshold(string $name): float
    {
        $default = self::SECURITY_THRESHOLDS[$name] ?? 0;
        $value = static::get('security.thresholds.' . $name, $default);

        return is_numeric($value) && (float) $value > 0 ? (float) $value : (float) $default;
    }

    /** Per minute and IP; 0 turns one check off. */
    public static function securityRate(string $name): int
    {
        $value = static::get('security.rate.' . $name, self::SECURITY_RATE[$name] ?? 0);

        return is_numeric($value) ? max(0, (int) $value) : (self::SECURITY_RATE[$name] ?? 0);
    }

    /** @return array{weight?: int, half_life?: int, enable?: bool} */
    public static function securityDetector(string $name): array
    {
        $raw = static::get('security.detectors.' . $name, []);

        if (!is_array($raw)) {
            return [];
        }

        $out = [];

        if (is_numeric($raw['weight'] ?? null)) {
            $out['weight'] = (int) $raw['weight'];
        }

        if (is_numeric($raw['half_life'] ?? null) && (int) $raw['half_life'] > 0) {
            $out['half_life'] = (int) $raw['half_life'];
        }

        if (array_key_exists('enable', $raw)) {
            $out['enable'] = (bool) $raw['enable'];
        }

        return $out;
    }

    public static function securityFormMinSeconds(): int
    {
        return max(0, (int) static::get('security.form.min_seconds', 3));
    }

    public static function securityFormMaxLinks(): int
    {
        return max(0, (int) static::get('security.form.max_links', 3));
    }

    public static function securityScoreBatch(): int
    {
        return max(100, min(50000, (int) static::get('security.score_batch', 5000)));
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
