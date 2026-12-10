<?php

namespace Elcreator\aAnalytics\Queue;

use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Container\Container;
use InvalidArgumentException;
use RuntimeException;

/**
 * Name => {@see Job} class. Queue rows store only the name and the payload, so a queued task
 * survives a deploy that renames a class, and a worker never instantiates a class taken from
 * the database.
 */
final class Jobs
{
    /** @var array<string, class-string<Job>> */
    private static array $jobs = [];

    /** @param class-string<Job> $class */
    public static function register(string $name, string $class): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_.\-]{0,47}$/', $name)) {
            throw new InvalidArgumentException('A job name may only contain lowercase letters, digits, "_", "." and "-": ' . $name);
        }

        self::$jobs[$name] = $class;
    }

    public static function has(string $name): bool
    {
        return isset(self::$jobs[$name]);
    }

    public static function forget(string $name): void
    {
        unset(self::$jobs[$name]);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::$jobs);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{message?: string, result?: array<string, mixed>}
     *
     * @throws RuntimeException for a name nothing registered
     */
    public static function run(string $name, array $payload = [], ?callable $report = null): array
    {
        $class = self::$jobs[$name] ?? null;

        if ($class === null) {
            throw new RuntimeException(Lang::get('queue_unknown_job', ['job' => $name]));
        }

        $job = Container::getInstance()->make($class);

        if (!$job instanceof Job) {
            throw new RuntimeException($class . ' is not an aAnalytics job.');
        }

        return $job->handle($payload, $report ?? static function (): void {
        });
    }
}
