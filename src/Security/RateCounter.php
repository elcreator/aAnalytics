<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Redactor;

/**
 * Per client IP and minute: requests, distinct paths and distinct numbers in one id family
 * (`/item/1..N`, `?page=1..N`), kept in APCu when it is enabled, else in the bound cache when
 * its store expires keys (redis, memcached), else in this process's memory (one PHP-FPM worker
 * only sees its own requests: install APCu or Redis for a useful count). Runs in the deferred
 * flush, never before the response. Keys are hashed, so no IP sits in shared memory in clear
 * text. Read-modify-write: in APCu without a lock, where a lost update only makes the counts a
 * little low; in a cache, slower to answer, under a short lock.
 */
final class RateCounter
{
    public const WINDOW = 60;

    public const RATE = 'rate';

    public const BREADTH = 'breadth';

    public const SEQUENTIAL = 'sequential';

    private const MAX_PATHS = 500;

    private const MAX_FAMILIES = 20;

    private const MAX_NUMBERS = 200;

    private const MEMORY_KEYS = 5000;

    private const EXPIRING_STORES = ['redis', 'memcached', 'apc'];

    /** @var array<string, array<string, mixed>> */
    private static array $memory = [];

    /**
     * Count one request; answers the checks whose threshold this request crossed (each at most
     * once per IP and minute), with the counts behind them.
     *
     * @return array{flags: list<string>, hits: int, paths: int, sequence: int, family: string}
     */
    public static function hit(string $ip, string $path, string $query, ?int $now = null): array
    {
        $now ??= time();
        $window = intdiv($now, self::WINDOW);
        $key = 'aa:rc:' . $window . ':' . substr(hash('sha256', $ip), 0, 24);
        $lock = self::lock($key);

        try {
            return self::count($key, $path, $query);
        } finally {
            try {
                $lock?->release();
            } catch (\Throwable) {
                // It expires by itself.
            }
        }
    }

    /** @return array{flags: list<string>, hits: int, paths: int, sequence: int, family: string} */
    private static function count(string $key, string $path, string $query): array
    {
        $state = self::load($key) ?? ['n' => 0, 'p' => [], 'q' => [], 'f' => []];

        $state['n']++;

        if (count($state['p']) < self::MAX_PATHS) {
            $state['p'][hash('crc32b', $path)] = 1;
        }

        $best = ['family' => '', 'count' => 0];

        foreach (self::numbers($path, $query) as $family => $number) {
            $family = substr(hash('crc32b', $family), 0, 8) . ':' . substr($family, 0, 60);

            if (!isset($state['q'][$family]) && count($state['q']) >= self::MAX_FAMILIES) {
                continue;
            }

            if (count($state['q'][$family] ?? []) < self::MAX_NUMBERS) {
                $state['q'][$family][$number] = 1;
            }

            $numbers = array_keys($state['q'][$family]);
            $count = count($numbers);

            // Sequential: many distinct ids packed into a narrow range, not a few far apart.
            if ($count > $best['count'] && max($numbers) - min($numbers) + 1 <= 3 * $count) {
                $best = ['family' => substr($family, 9), 'count' => $count];
            }
        }

        $checks = [
            self::RATE => [$state['n'], Config::securityRate('hits')],
            self::BREADTH => [count($state['p']), Config::securityRate('paths')],
            self::SEQUENTIAL => [$best['count'], Config::securityRate('sequential')],
        ];
        $flags = [];

        foreach ($checks as $flag => [$value, $limit]) {
            if ($limit > 0 && $value >= $limit && !isset($state['f'][$flag])) {
                $state['f'][$flag] = 1;
                $flags[] = $flag;
            }
        }

        self::store($key, $state);

        return ['flags' => $flags, 'hits' => $state['n'], 'paths' => count($state['p']), 'sequence' => $best['count'], 'family' => $best['family']];
    }

    public static function reset(): void
    {
        self::$memory = [];
    }

    /**
     * True when the bound cache can hold the counts for all workers where APCu is off: an
     * expiring store that keeps what is written. Memcached does not throw when it is down, so a
     * key that lives for some seconds is written and read back.
     */
    public static function sharedCache(): bool
    {
        $cache = self::cache();

        // The `apc` store is APCu itself.
        if ($cache === null || $cache->getDefaultDriver() === 'apc') {
            return false;
        }

        try {
            return self::answers($cache);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function answers(object $cache): bool
    {
        $value = bin2hex(random_bytes(4));

        return $cache->put('aa:rc:probe:' . $value, $value, 10) !== false && $cache->get('aa:rc:probe:' . $value) === $value;
    }

    /**
     * Numeric id families of one request: the last numeric path segment (`/item/#`) and every
     * numeric query value (`/list?page`).
     *
     * @return array<string, int>
     */
    public static function numbers(string $path, string $query): array
    {
        $out = [];

        if (preg_match('~^(.*/)(\d{1,9})(/?)$~', $path, $m) === 1) {
            $out[$m[1] . '#' . $m[3]] = (int) $m[2];
        }

        if ($query !== '') {
            parse_str($query, $params);

            foreach ($params as $name => $value) {
                // A numeric `code` or `token` is a secret, not a page number: never into the counter.
                if (is_string($value) && preg_match('~^\d{1,9}$~', $value) === 1 && !Redactor::isSensitive((string) $name)) {
                    $out[$path . '?' . $name] = (int) $value;
                }
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function load(string $key): ?array
    {
        if (self::apcu()) {
            $value = apcu_fetch($key, $success);

            return $success && is_array($value) ? $value : null;
        }

        $cache = self::cache();

        if ($cache !== null) {
            try {
                $value = $cache->get($key);

                if (is_array($value)) {
                    return $value;
                }
            } catch (\Throwable) {
                // Fall back to memory.
            }
        }

        return self::$memory[$key] ?? null;
    }

    private static function store(string $key, array $state): void
    {
        if (self::apcu()) {
            apcu_store($key, $state, self::WINDOW * 2);

            return;
        }

        $cache = self::cache();

        if ($cache !== null) {
            try {
                // Memcached answers false when it is down.
                if ($cache->put($key, $state, self::WINDOW * 2) !== false) {
                    return;
                }
            } catch (\Throwable) {
                // Fall back to memory.
            }
        }

        if (count(self::$memory) >= self::MEMORY_KEYS) {
            self::$memory = [];
        }

        self::$memory[$key] = $state;
    }

    /** Waits at most half a second; then, or where the cache has no locks, the request is counted without one. */
    private static function lock(string $key): ?object
    {
        $cache = self::apcu() ? null : self::cache();

        try {
            $lock = $cache?->lock($key . ':lock', 5);

            for ($try = 0; is_object($lock) && $try < 50; $try++) {
                if ($lock->get()) {
                    return $lock;
                }

                // Memcached also answers false when it is down: then there is nothing to wait for.
                if ($try === 0 && !self::answers($cache)) {
                    return null;
                }

                usleep(10_000);
            }
        } catch (\Throwable) {
            // No lock.
        }

        return null;
    }

    private static function apcu(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    /**
     * The bound cache when its default store expires keys by itself (redis, memcached, apc);
     * null otherwise. The file and database stores delete an expired key only when it is read
     * again, and these per-minute keys never are: they would pile up.
     */
    private static function cache(): ?object
    {
        try {
            if (function_exists('app') && app()->bound('cache')) {
                $cache = app('cache');

                if (!is_object($cache) || !method_exists($cache, 'getDefaultDriver') || !in_array($cache->getDefaultDriver(), self::EXPIRING_STORES, true)) {
                    return null;
                }

                // is_callable: CacheManager forwards get and put through __call.
                return is_callable([$cache, 'get']) && is_callable([$cache, 'put']) ? $cache : null;
            }
        } catch (\Throwable) {
            // No cache.
        }

        return null;
    }
}
