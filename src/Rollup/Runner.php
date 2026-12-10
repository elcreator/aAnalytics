<?php

namespace Elcreator\aAnalytics\Rollup;

use Carbon\Carbon;
use Elcreator\aAnalytics\Goals\Goals;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Salt;
use Illuminate\Support\Facades\DB;

/**
 * One `aa:rollup` pass. The watermark in `aa_rollup_state` (last raw id folded in, per source
 * table) only tells which days changed; each changed (site, day) is then recomputed from scratch
 * by {@see Day} and its rollup rows replaced in one transaction. Running a pass twice therefore
 * changes nothing, and a pass that dies half-way is simply redone.
 *
 * Dirty days: from the oldest `ts` among rows above the watermark through today, plus always
 * yesterday and today, which covers engagement beacons (they UPDATE a hit up to 24 h old,
 * without a new id) and rows whose ids committed out of order.
 */
final class Runner
{
    public const STATE = 'aa_rollup_state';

    /** Raw table => watermark name. */
    public const SOURCES = ['aa_hits' => 'hits', 'aa_events' => 'events', 'aa_vitals' => 'vitals'];

    public function __construct(private readonly Day $day = new Day())
    {
    }

    /** @return array{days: int, rows: int} (site, day) pairs recomputed and rollup rows written */
    public function run(?\DateTimeInterface $now = null): array
    {
        $now ??= Carbon::now();
        // A long-lived worker must see goals edited since its last pass.
        Goals::reset();
        $today = Salt::day($now);
        $marks = [];
        $from = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');

        foreach (self::SOURCES as $table => $name) {
            $last = (int) DB::table(self::STATE)->where('name', $name)->value('last_id');
            $max = (int) DB::table($table)->max('id');
            $marks[$name] = $max;

            if ($max > $last) {
                $oldest = DB::table($table)->where('id', '>', $last)->where('id', '<=', $max)->min('ts');
                $oldest = $oldest !== null ? substr((string) $oldest, 0, 10) : $from;
                $from = min($from, $oldest);
            }
        }

        $from = max($from, self::floor($now));

        $days = 0;
        $rows = 0;

        foreach ($this->sitesSince($from) as $site => $siteDays) {
            foreach ($siteDays as $day) {
                $rows += $this->recompute($site, $day);
                $days++;
            }
        }

        // last_ts is the pass time: every day up to it has been recomputed from complete raw data.
        $stamp = \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');

        foreach ($marks as $name => $max) {
            DB::table(self::STATE)->updateOrInsert(['name' => $name], ['last_id' => $max, 'last_ts' => $stamp, 'updated_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        }

        return ['days' => $days, 'rows' => $rows];
    }

    /**
     * Replace one (site, day) of every rollup with a fresh computation. Also used by the eraser.
     * A day with no raw rows left ends up with no rollup rows.
     */
    public function recompute(string $siteKey, string $day): int
    {
        $tables = $this->day->build($siteKey, $day);

        return DB::transaction(function () use ($tables, $siteKey, $day) {
            $written = 0;

            foreach ($tables as $table => $rows) {
                DB::table($table)->where('day', $day)->where('site_key', $siteKey)->delete();

                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table($table)->insert($chunk);
                    $written += count($chunk);
                }
            }

            return $written;
        });
    }

    /**
     * The oldest day whose raw rows are still complete: older days may be partly pruned, so they
     * are never recomputed (that would wipe rollups kept indefinitely).
     */
    public static function floor(?\DateTimeInterface $now = null): string
    {
        return (new \DateTimeImmutable(Salt::day($now)))->modify('-' . Config::rawRetentionDays() . ' days')->format('Y-m-d');
    }

    /** The day of the last pass (null before the first one): pruning never goes past it. */
    public static function watermarkDay(): ?string
    {
        $ts = DB::table(self::STATE)->where('name', self::SOURCES['aa_hits'])->value('last_ts');

        return $ts !== null ? substr((string) $ts, 0, 10) : null;
    }

    /** @return array<string, list<string>> site key => days since `$from` that have raw rows, oldest first */
    private function sitesSince(string $from): array
    {
        $start = $from . ' 00:00:00';
        $found = [];

        foreach (array_keys(self::SOURCES) as $table) {
            $rows = DB::table($table)
                ->selectRaw('site_key, substr(ts, 1, 10) as day')
                ->where('ts', '>=', $start)
                ->groupByRaw('site_key, substr(ts, 1, 10)')
                ->get();

            foreach ($rows as $row) {
                $found[(string) $row->site_key][(string) $row->day] = true;
            }
        }

        // A day that had rollups but lost every raw row (erased) must be emptied too.
        foreach (Day::TABLES as $name) {
            foreach (DB::table(Day::table($name))->select(['site_key', 'day'])->where('day', '>=', $from)->distinct()->get() as $row) {
                $found[(string) $row->site_key][substr((string) $row->day, 0, 10)] = true;
            }
        }

        $sites = [];

        foreach ($found as $site => $days) {
            $days = array_keys($days);
            sort($days);
            $sites[$site] = $days;
        }

        ksort($sites);

        return $sites;
    }
}
