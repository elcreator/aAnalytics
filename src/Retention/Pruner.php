<?php

namespace Elcreator\aAnalytics\Retention;

use Carbon\Carbon;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Salt;
use Illuminate\Support\Facades\DB;

/**
 * `aa:prune`: deletes raw rows past their retention, always at a whole-day boundary.
 *
 * - aa_hits, aa_events, aa_vitals: `retention.raw_days`. None of them is ever pruned past
 *   the day of the last rollup pass, so nothing is deleted before it was rolled up (and no
 *   half-pruned day is ever recomputed into a wrong rollup; see {@see Runner::floor()}).
 * - aa_signals, aa_actor_evidence and aa_bot_checks (raw IPs, evidence about them):
 *   `retention.security_days`; so are aa_actors not seen since, unless an edge action on them
 *   is still running (a block without expiry stays).
 * - aa_beacons (retry claims): a couple of days; a retry never comes later than that.
 *
 * Partitioned tables drop whole partitions first; a batched DELETE by id then removes whatever
 * is left (unpartitioned tables, SQLite, rows in a partition that is kept).
 */
final class Pruner
{
    public const BATCH = 5000;

    public const CLAIM_DAYS = 2;

    /**
     * @return array<string, array{cutoff: ?string, rows: int, partitions: int}> per table; a null
     *         cutoff means skipped (no rollup pass yet)
     */
    public function run(?\DateTimeInterface $now = null): array
    {
        $now ??= Carbon::now();
        $today = Salt::day($now);
        $raw = Runner::floor($now);
        $rolled = Runner::watermarkDay();
        $rolledCutoff = $rolled === null ? null : min($raw, $rolled);
        $security = self::shift($today, -Config::securityRetentionDays());

        $plan = [
            'aa_hits' => [$rolledCutoff, 'id'],
            'aa_events' => [$rolledCutoff, 'id'],
            'aa_vitals' => [$rolledCutoff, 'id'],
            'aa_signals' => [$security, 'id'],
            'aa_actor_evidence' => [$security, 'id'],
            'aa_bot_checks' => [$security, 'actor_key'],
            'aa_beacons' => [self::shift($today, -self::CLAIM_DAYS), 'beacon'],
        ];

        $result = ['aa_actors' => ['cutoff' => $security, 'rows' => $this->pruneActors($security . ' 00:00:00', $now), 'partitions' => 0]];

        foreach ($plan as $table => [$cutoff, $key]) {
            if ($cutoff === null) {
                $result[$table] = ['cutoff' => null, 'rows' => 0, 'partitions' => 0];

                continue;
            }

            $partitions = in_array($table, Partitions::TABLES, true) ? Partitions::dropBefore($table, $cutoff) : 0;

            $result[$table] = [
                'cutoff' => $cutoff,
                'rows' => $this->deleteBefore($table, $key, $cutoff . ' 00:00:00'),
                'partitions' => $partitions,
            ];
        }

        return $result;
    }

    /** Batches by key so no single statement locks or logs a whole table. */
    public function deleteBefore(string $table, string $key, string $before): int
    {
        $deleted = 0;

        do {
            $keys = DB::table($table)->where('ts', '<', $before)->orderBy($key)->limit(self::BATCH)->pluck($key)->all();

            if ($keys === []) {
                break;
            }

            $deleted += DB::table($table)->whereIn($key, $keys)->where('ts', '<', $before)->delete();
        } while (count($keys) === self::BATCH);

        return $deleted;
    }

    /**
     * Actors (IPs in hex, their scores) not seen since the security cutoff, unless an edge
     * action on them is still running.
     */
    public function pruneActors(string $before, \DateTimeInterface $now): int
    {
        $stamp = Carbon::instance($now)->format('Y-m-d H:i:s');
        $deleted = 0;

        do {
            $keys = DB::table('aa_actors')
                ->where('last_seen', '<', $before)
                ->where(static fn ($q) => $q->where('status', 'observe')->orWhere(static fn ($q) => $q->whereNotNull('status_until')->where('status_until', '<', $stamp)))
                ->orderBy('key')
                ->limit(self::BATCH)
                ->pluck('key')
                ->all();

            if ($keys === []) {
                break;
            }

            $deleted += DB::table('aa_actors')->whereIn('key', $keys)->delete();
        } while (count($keys) === self::BATCH);

        return $deleted;
    }

    private static function shift(string $day, int $days): string
    {
        return (new \DateTimeImmutable($day))->modify($days . ' days')->format('Y-m-d');
    }
}
