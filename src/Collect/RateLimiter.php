<?php

namespace Elcreator\aAnalytics\Collect;

/**
 * A fixed one-minute window per actor, kept in APCu when it is enabled, else in this process's
 * memory (which only limits within one long-lived worker). Never the database: this runs before
 * the response. Keys are hashed, so no IP sits in shared memory in clear text.
 */
final class RateLimiter
{
    public const WINDOW = 60;

    /** @var array<string, array{int, int}> key => [window start, count] */
    private static array $memory = [];

    private const MEMORY_KEYS = 10000;

    /** True when the hit is within the limit; a limit of 0 or less allows everything. */
    public static function attempt(string $actor, int $limit, ?int $now = null): bool
    {
        if ($limit <= 0) {
            return true;
        }

        $now ??= time();
        $window = intdiv($now, self::WINDOW);
        $key = 'aa:rl:' . $window . ':' . substr(hash('sha256', $actor), 0, 24);

        if (self::apcu()) {
            $count = apcu_inc($key, 1, $success, self::WINDOW * 2);

            if ($success && is_int($count)) {
                return $count <= $limit;
            }
        }

        return self::memory($key, $window, $limit);
    }

    public static function reset(): void
    {
        self::$memory = [];
    }

    private static function memory(string $key, int $window, int $limit): bool
    {
        if (count(self::$memory) >= self::MEMORY_KEYS) {
            self::$memory = array_filter(self::$memory, static fn (array $entry) => $entry[0] === $window);

            if (count(self::$memory) >= self::MEMORY_KEYS) {
                self::$memory = [];
            }
        }

        $count = (self::$memory[$key][1] ?? 0) + 1;
        self::$memory[$key] = [$window, $count];

        return $count <= $limit;
    }

    /** True when this PHP counts in APCu, shared by its workers. */
    public static function apcu(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }
}
