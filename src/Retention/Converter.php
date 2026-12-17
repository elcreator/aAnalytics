<?php

namespace Elcreator\aAnalytics\Retention;

use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partitions a raw table that already holds rows without stopping its writers. A plain `ALTER
 * TABLE ... PARTITION BY` holds every insert until the rewrite is over (minutes on a million
 * rows), and the deferred flushes waiting for it would use up the site's PHP workers.
 *
 * Instead: an empty partitioned copy (`<table>_new`) is filled in small batches, the two tables
 * are swapped with one atomic RENAME, and what changed meanwhile is carried over from the old
 * table (`<table>_old`), which is then dropped. A pass that dies before the swap leaves only a
 * copy to throw away, one that dies after it is finished by the next {@see Partitions::ensure()}.
 */
final class Converter
{
    public const BATCH = 5000;

    /** Rows still changed after they were written (engagement, bot checks) are younger than this. */
    private const CHANGING_DAYS = 4;

    /** Ids left free for rows the old table takes between the last batch and the swap. */
    private const ID_GAP = 100000;

    /** Seconds the swap may wait for open transactions; new writes queue behind it meanwhile. */
    private const SWAP_WAIT = 5;

    private const SWAP_TRIES = 5;

    /**
     * @param (callable(int): void)|null $progress percent done
     * @return string created | busy (another pass is converting this table)
     */
    public static function convert(string $table, string $start, string $through, ?callable $progress = null): string
    {
        if (!self::lock($table)) {
            return 'busy';
        }

        [$live, $new, $old] = self::names($table);

        try {
            DB::statement("DROP TABLE IF EXISTS `{$new}`");
            DB::statement("CREATE TABLE `{$new}` LIKE `{$live}`");
            DB::statement(Partitions::createSql($new, $start, $through));

            self::copy($live, $new, $progress);

            $next = self::maxId($live) + self::ID_GAP;
            DB::statement("ALTER TABLE `{$new}` AUTO_INCREMENT = {$next}");
            self::swap($live, $new, $old, $table);
            self::finish($live, $old, $table);
        } catch (\Throwable $e) {
            // Before the swap this is the copy, after it the name is free: never the live table.
            DB::statement("DROP TABLE IF EXISTS `{$new}`");

            throw $e;
        } finally {
            self::unlock($table);
        }

        return 'created';
    }

    /** Clean up after a pass that died: finish a swapped table, drop a copy that never was. */
    public static function recover(string $table): void
    {
        if (!self::pending($table) || !self::lock($table)) {
            return;
        }

        [$live, $new, $old] = self::names($table);

        try {
            if (Schema::hasTable($table . '_old') && Partitions::names($table) !== []) {
                self::finish($live, $old, $table);
            }

            DB::statement("DROP TABLE IF EXISTS `{$new}`");
        } finally {
            self::unlock($table);
        }
    }

    /** Whether rows of the table exist twice right now: `aa:erase` must not miss the other copy. */
    public static function pending(string $table): bool
    {
        return Partitions::supported() && (Schema::hasTable($table . '_new') || Schema::hasTable($table . '_old'));
    }

    private static function copy(string $from, string $to, ?callable $progress): void
    {
        $max = max(1, self::maxId($from));
        $last = 0;

        do {
            [$upper, $count] = self::batch($from, $last);

            if ($count === 0) {
                return;
            }

            DB::insert("INSERT INTO `{$to}` SELECT * FROM `{$from}` WHERE `id` > ? AND `id` <= ?", [$last, $upper]);
            $last = $upper;

            if ($progress !== null) {
                $progress(min(99, (int) (100 * $last / $max)));
            }

            usleep(10000);
        } while ($count === self::BATCH);
    }

    private static function swap(string $live, string $new, string $old, string $table): void
    {
        $wait = (int) DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS s')->s;
        DB::statement('SET SESSION lock_wait_timeout = ' . self::SWAP_WAIT);

        try {
            for ($try = 1; ; $try++) {
                try {
                    DB::statement("RENAME TABLE `{$live}` TO `{$old}`, `{$new}` TO `{$live}`");

                    return;
                } catch (\Throwable $e) {
                    // 1205: lock wait timeout. Let the queued writes through before the next try.
                    if (!str_contains($e->getMessage(), '1205')) {
                        throw $e;
                    }

                    if ($try === self::SWAP_TRIES) {
                        throw new \RuntimeException(Lang::get('partitions_swap_failed', ['table' => $table]), 0, $e);
                    }

                    sleep(2);
                }
            }
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = ' . $wait);
        }
    }

    /** Rows the copy missed and changes to rows it already had; safe to run twice. */
    private static function finish(string $live, string $old, string $table): void
    {
        $newest = DB::selectOne("SELECT MAX(`ts`) AS ts FROM `{$old}`")->ts;

        if ($newest !== null) {
            $since = (new \DateTimeImmutable((string) $newest))->modify('-' . self::CHANGING_DAYS . ' days')->format('Y-m-d H:i:s');
            $last = (int) DB::selectOne("SELECT MIN(`id`) AS id FROM `{$old}` WHERE `ts` >= ?", [$since])->id - 1;

            while (true) {
                [$upper, $count] = self::batch($old, $last);

                if ($count === 0) {
                    break;
                }

                DB::insert("INSERT IGNORE INTO `{$live}` SELECT * FROM `{$old}` WHERE `id` > ? AND `id` <= ?", [$last, $upper]);

                if ($table === 'aa_hits') {
                    DB::update(
                        "UPDATE `{$live}` l JOIN `{$old}` o ON o.`id` = l.`id` AND o.`ts` = l.`ts`"
                        . ' SET l.`engaged_ms` = GREATEST(l.`engaged_ms`, o.`engaged_ms`), l.`scroll_pct` = GREATEST(l.`scroll_pct`, o.`scroll_pct`),'
                        . " l.`bot_check` = IF(l.`bot_check` = '', o.`bot_check`, l.`bot_check`)"
                        . ' WHERE o.`id` > ? AND o.`id` <= ?'
                        . ' AND (o.`engaged_ms` > l.`engaged_ms` OR o.`scroll_pct` > l.`scroll_pct` OR o.`bot_check` <> l.`bot_check`)',
                        [$last, $upper],
                    );
                }

                $last = $upper;
            }
        }

        DB::statement("DROP TABLE `{$old}`");
    }

    /** @return array{0: int, 1: int} the last id of the next batch and its size */
    private static function batch(string $table, int $after): array
    {
        $row = DB::selectOne("SELECT MAX(`id`) AS id, COUNT(*) AS n FROM (SELECT `id` FROM `{$table}` WHERE `id` > ? ORDER BY `id` LIMIT " . self::BATCH . ') b', [$after]);

        return [(int) $row->id, (int) $row->n];
    }

    private static function maxId(string $table): int
    {
        return (int) DB::selectOne("SELECT MAX(`id`) AS id FROM `{$table}`")->id;
    }

    /** @return array{0: string, 1: string, 2: string} live, new, old with the table prefix */
    private static function names(string $table): array
    {
        $live = DB::getTablePrefix() . $table;

        return [$live, $live . '_new', $live . '_old'];
    }

    /** A named lock of this connection: the server frees it when the process dies. */
    private static function lock(string $table): bool
    {
        return (int) DB::selectOne('SELECT GET_LOCK(?, 0) AS l', [self::lockName($table)])->l === 1;
    }

    private static function unlock(string $table): void
    {
        DB::selectOne('SELECT RELEASE_LOCK(?) AS l', [self::lockName($table)]);
    }

    private static function lockName(string $table): string
    {
        return 'aa_part_' . md5(DB::connection()->getDatabaseName() . '.' . DB::getTablePrefix() . $table);
    }
}
