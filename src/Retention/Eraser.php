<?php

namespace Elcreator\aAnalytics\Retention;

use Elcreator\aAnalytics\Rollup\Runner;
use Illuminate\Support\Facades\DB;

/**
 * `aa:erase --visitor=`: removes one visitor's raw rows (hits, events, live sessions) and
 * cookie-mode identity links, then recomputes the rollup days they touched, so no count still
 * contains them. Days older than {@see Runner::floor()} are not recomputed: their raw data is
 * already partly pruned and the rollups hold no visitor ids.
 *
 * Only meaningful in cookie mode, where the visitor id is stable. In cookieless mode the hash
 * rotates daily and cannot be traced back to a person, which the command explains.
 */
final class Eraser
{
    /** A visitor id as reports and the CLI show it: the 8-byte hash in hex. */
    public static function parse(string $visitor): ?string
    {
        $visitor = strtolower(trim($visitor));

        return preg_match('/^[0-9a-f]{16}$/', $visitor) ? (string) hex2bin($visitor) : null;
    }

    /** @return array{hits: int, events: int, sessions: int, identities: int, days: int} */
    public function erase(string $visitor, ?\DateTimeInterface $now = null): array
    {
        $bytes = self::parse($visitor);

        if ($bytes === null) {
            throw new \InvalidArgumentException('A visitor id is 16 hexadecimal characters.');
        }

        $touched = [];

        foreach (['aa_hits', 'aa_events'] as $table) {
            $rows = DB::table($table)->selectRaw('site_key, substr(ts, 1, 10) as day')->where('visitor', $bytes)->groupByRaw('site_key, substr(ts, 1, 10)')->get();

            foreach ($rows as $row) {
                $touched[(string) $row->site_key . "\0" . (string) $row->day] = [(string) $row->site_key, (string) $row->day];
            }
        }

        $result = DB::transaction(static fn () => [
            'hits' => DB::table('aa_hits')->where('visitor', $bytes)->delete(),
            'events' => DB::table('aa_events')->where('visitor', $bytes)->delete(),
            'sessions' => DB::table('aa_sessions_live')->where('visitor', $bytes)->delete(),
            'identities' => DB::table('aa_identities')->where('visitor_cookie', strtolower(trim($visitor)))->delete(),
        ]);

        $floor = Runner::floor($now);
        $runner = new Runner();
        $days = 0;

        foreach ($touched as [$site, $day]) {
            if ($day >= $floor) {
                $runner->recompute($site, $day);
                $days++;
            }
        }

        return $result + ['days' => $days];
    }
}
