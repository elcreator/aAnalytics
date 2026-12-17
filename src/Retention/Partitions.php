<?php

namespace Elcreator\aAnalytics\Retention;

use Elcreator\aAnalytics\Support\Config;
use Illuminate\Support\Facades\DB;

/**
 * Daily `RANGE (TO_DAYS(ts))` partitions of the raw tables on MySQL/MariaDB, so pruning drops a
 * partition instead of deleting rows. Other drivers (SQLite in tests) have none and prune with
 * batched DELETE.
 *
 * Naming: `pYYYYMMDD` holds every row whose day is at most that date (`VALUES LESS THAN` the
 * next day). Daily partitions hold exactly their day; the first one, made when a table is
 * converted, also holds everything older. `pmax` (MAXVALUE) catches rows past the last day.
 * A partition `pX` can be dropped once X is before the prune cutoff.
 *
 * Converting a table that already has rows copies all of them ({@see Converter}), so the
 * scheduled run converts only empty tables; `aa:partitions --init` and the doctor's button
 * convert the rest on purpose.
 */
final class Partitions
{
    public const TABLES = ['aa_hits', 'aa_events', 'aa_vitals', 'aa_signals'];

    public const MAX = 'pmax';

    /** Days of partitions kept ready ahead of today. */
    public const AHEAD = 7;

    public static function supported(): bool
    {
        try {
            return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> partition names of a table (empty: not partitioned or not supported) */
    public static function names(string $table): array
    {
        if (!self::supported()) {
            return [];
        }

        $rows = DB::select(
            'SELECT PARTITION_NAME AS name FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND PARTITION_NAME IS NOT NULL ORDER BY PARTITION_ORDINAL_POSITION',
            [DB::getTablePrefix() . $table],
        );

        return array_map(static fn ($row) => (string) $row->name, $rows);
    }

    /**
     * Partition a table or add the days up to today + AHEAD.
     *
     * @param (callable(int): void)|null $progress percent of a conversion
     * @return string what happened: unsupported | skipped (has rows, no --init) | created | extended | current | busy
     */
    public static function ensure(string $table, string $today, bool $init = false, ?callable $progress = null): string
    {
        if (!self::supported()) {
            return 'unsupported';
        }

        Converter::recover($table);

        $through = self::shift($today, self::AHEAD);
        $names = self::names($table);

        if ($names === []) {
            $empty = !DB::table($table)->exists();

            if (!$init && !$empty) {
                return 'skipped';
            }

            $oldest = DB::table($table)->min('ts');
            $start = $oldest !== null ? min($today, substr((string) $oldest, 0, 10)) : $today;
            // Older rows share the first partition: MySQL allows 8192 partitions per table.
            $start = max($start, self::shift($today, -Config::rawRetentionDays()));

            if (!$empty) {
                return Converter::convert($table, $start, $through, $progress);
            }

            DB::statement(self::createSql(DB::getTablePrefix() . $table, $start, $through));

            return 'created';
        }

        $sql = self::extendSql(DB::getTablePrefix() . $table, $names, $through);

        if ($sql === null) {
            return 'current';
        }

        DB::statement($sql);

        return 'extended';
    }

    /** @return int partitions dropped; 0 on a table that is not partitioned */
    public static function dropBefore(string $table, string $cutoff): int
    {
        $drop = self::droppable(self::names($table), $cutoff);

        if ($drop !== []) {
            DB::statement(self::dropSql(DB::getTablePrefix() . $table, $drop));
        }

        return count($drop);
    }

    /** First partition `p<start>` also holds every older row; then one per day through `$through`, then pmax. */
    public static function createSql(string $prefixed, string $start, string $through): string
    {
        $parts = array_map([self::class, 'definition'], self::days($start, $through));
        $parts[] = 'PARTITION ' . self::MAX . ' VALUES LESS THAN MAXVALUE';

        return 'ALTER TABLE `' . $prefixed . '` PARTITION BY RANGE (TO_DAYS(`ts`)) (' . implode(', ', $parts) . ')';
    }

    /** Split pmax into the missing days after the last daily partition; null when nothing is missing. */
    public static function extendSql(string $prefixed, array $names, string $through): ?string
    {
        $last = null;

        foreach ($names as $name) {
            $day = self::dayOf($name);

            if ($day !== null && ($last === null || $day > $last)) {
                $last = $day;
            }
        }

        if ($last === null || $last >= $through) {
            return null;
        }

        $parts = array_map([self::class, 'definition'], self::days(self::shift($last, 1), $through));
        $parts[] = 'PARTITION ' . self::MAX . ' VALUES LESS THAN MAXVALUE';

        return 'ALTER TABLE `' . $prefixed . '` REORGANIZE PARTITION ' . self::MAX . ' INTO (' . implode(', ', $parts) . ')';
    }

    /**
     * @param list<string> $names
     * @return list<string> partitions holding only days before `$cutoff`; never the last daily one or pmax
     */
    public static function droppable(array $names, string $cutoff): array
    {
        $daily = array_values(array_filter($names, static fn (string $name) => self::dayOf($name) !== null));
        // MySQL refuses to drop every partition; keeping the newest daily one also keeps extendSql anchored.
        array_pop($daily);

        return array_values(array_filter($daily, static fn (string $name) => self::dayOf($name) < $cutoff));
    }

    /** @param list<string> $names */
    public static function dropSql(string $prefixed, array $names): string
    {
        return 'ALTER TABLE `' . $prefixed . '` DROP PARTITION ' . implode(', ', $names);
    }

    /** `p20261210` => `2026-12-10`; null for pmax and foreign names. */
    public static function dayOf(string $name): ?string
    {
        return preg_match('/^p(\d{4})(\d{2})(\d{2})$/', $name, $m) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
    }

    private static function definition(string $day): string
    {
        return 'PARTITION p' . str_replace('-', '', $day) . " VALUES LESS THAN (TO_DAYS('" . self::shift($day, 1) . "'))";
    }

    /** @return list<string> */
    private static function days(string $from, string $through): array
    {
        $days = [];

        for ($day = $from; $day <= $through; $day = self::shift($day, 1)) {
            $days[] = $day;
        }

        return $days;
    }

    private static function shift(string $day, int $days): string
    {
        return (new \DateTimeImmutable($day))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }
}
