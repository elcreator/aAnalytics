<?php

namespace Elcreator\aAnalytics\Collect;

use Elcreator\aAnalytics\Classify\BotClaims;
use Elcreator\aAnalytics\Security\Sensors;
use Elcreator\aAnalytics\Support\VisitorHash;
use Illuminate\Support\Facades\Log;

/**
 * The records of the current request, in memory. The first append schedules one flush through
 * `evo()->deferAfterResponse()`, so nothing touches the database before the response is out.
 * State is static and cleared by every flush, which also keeps worker-mode runtimes (FrankenPHP)
 * from carrying records into the next request.
 */
final class Buffer
{
    /** @var list<Record> */
    private static array $records = [];

    private static bool $scheduled = false;

    public static function add(Record $record): void
    {
        self::$records[] = $record;

        if (!self::$scheduled) {
            self::$scheduled = true;
            self::schedule();
        }
    }

    /** @return list<Record> */
    public static function pending(): array
    {
        return self::$records;
    }

    /**
     * Hash, run the download guard, the security sensors and the bot claims, strip the IP and user agent, and hand the records to the writer. Failures are
     * swallowed: analytics must never break the request it rides on.
     */
    public static function flush(): int
    {
        $records = self::$records;
        self::reset();

        if ($records === []) {
            return 0;
        }

        try {
            $records = self::hash($records);

            try {
                $records = array_merge($records, DownloadGuard::inspect($records));
            } catch (\Throwable $e) {
                self::report($e);
            }

            try {
                $records = array_merge($records, Sensors::inspect($records));
            } catch (\Throwable $e) {
                self::report($e);
            }

            try {
                $records = BotClaims::process($records);
            } catch (\Throwable $e) {
                self::report($e);
            }

            return self::writer()->write(self::strip($records));
        } catch (\Throwable $e) {
            self::report($e);

            return 0;
        }
    }

    public static function reset(): void
    {
        self::$records = [];
        self::$scheduled = false;
    }

    /** The bound writer when there is a valid one, else the database. */
    public static function writer(): Writer
    {
        try {
            if (function_exists('app') && app()->bound(Writer::BINDING)) {
                $writer = app(Writer::BINDING);

                if ($writer instanceof Writer) {
                    return $writer;
                }
            }
        } catch (\Throwable) {
            // A broken binding falls back to the database.
        }

        return new DbWriter();
    }

    /**
     * @param list<Record> $records
     * @return list<Record>
     */
    private static function hash(array $records): array
    {
        $memo = [];

        foreach ($records as $record) {
            if ($record->wantsVisitor()) {
                $key = $record->siteKey . "\0" . $record->ip . "\0" . $record->userAgent;
                $memo[$key] ??= VisitorHash::make((string) $record->ip, (string) $record->userAgent, $record->siteKey, new \DateTimeImmutable($record->ts));
                $record->visitor = $memo[$key];
            }
        }

        return $records;
    }

    /**
     * No writer ever sees an IP or a user agent (a signal row carries its packed IP in `row`).
     *
     * @param list<Record> $records
     * @return list<Record>
     */
    private static function strip(array $records): array
    {
        foreach ($records as $record) {
            $record->ip = null;
            $record->userAgent = null;
            $record->security = null;
        }

        return $records;
    }

    private static function schedule(): void
    {
        try {
            $evo = function_exists('evo') ? evo() : null;

            if ($evo !== null && method_exists($evo, 'deferAfterResponse')) {
                $evo->deferAfterResponse(static fn () => self::flush());

                return;
            }
        } catch (\Throwable) {
            // No CMS instance: fall through to a plain shutdown function.
        }

        register_shutdown_function(static fn () => self::flush());
    }

    private static function report(\Throwable $e): void
    {
        try {
            if (app()->bound('log')) {
                Log::warning('aAnalytics: buffered hits were not written: ' . $e->getMessage());
            }
        } catch (\Throwable) {
            // Nowhere to report to.
        }
    }
}
