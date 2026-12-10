<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\Signal;
use Illuminate\Support\Facades\DB;

/**
 * A browser-looking client that never ran the beacon (Part 5's no-js), counted only for actors
 * another detector flagged in the same pass: alone it is a reader with JavaScript off. Runs
 * last. The visitor hashes come from the sensors' signals ({@see noJs()} for the rule).
 */
final class NoJsClient extends AbstractDetector
{
    public const NAME = 'no_js_client';

    public const WEIGHT = 5;

    public function observe(Batch $batch): array
    {
        $flagged = [];

        foreach ($batch->deltas() as $delta) {
            if ($delta->delta > 0 && $delta->detector !== self::NAME) {
                $flagged[$delta->actorKey] = true;
            }
        }

        if ($flagged === []) {
            return [];
        }

        $byActor = [];

        foreach ($batch->signals as $signal) {
            $actor = $signal->actor();

            if ($actor !== null && isset($flagged[$actor['key']]) && $signal->visitor() !== '') {
                $byActor[$actor['key']][] = $signal;
            }
        }

        $out = [];

        foreach ($byActor as $key => $signals) {
            if ($batch->verifiedBot($key)) {
                continue;
            }

            $nojs = array_values(array_filter(self::visitorDays($signals), static fn (array $vd) => self::noJs($vd[0], $vd[1], $vd[2])));

            if ($nojs !== []) {
                $delta = $this->delta($signals, $this->weight(), 'no_js', ['visitors' => count($nojs)]);

                if ($delta !== null) {
                    $out[] = $delta;
                }
            }
        }

        return $out;
    }

    /**
     * @param list<Signal> $signals
     * @return list<array{string, string, string}> distinct (visitor hex, site key, day)
     */
    private static function visitorDays(array $signals): array
    {
        $out = [];

        foreach ($signals as $signal) {
            $day = substr($signal->ts, 0, 10);
            $out[$signal->visitor() . $signal->siteKey . $day] = [$signal->visitor(), $signal->siteKey, $day];
        }

        return array_values($out);
    }

    /**
     * Part 5's rule, per visitor and day: server hits with a browser UA (not '' or Other), no
     * beacon row of that visitor, on a site-day that has beacons at all (else the beacon is
     * simply not installed, or blocked for everyone).
     */
    private static function noJs(string $visitor, string $siteKey, string $day): bool
    {
        try {
            $range = static fn () => DB::table('aa_hits')
                ->where('site_key', $siteKey)
                ->where('ts', '>=', $day . ' 00:00:00')
                ->where('ts', '<=', $day . ' 23:59:59');

            $rows = $range()
                ->where('visitor', hex2bin($visitor))
                ->selectRaw("coalesce(sum(case when source = 'beacon' then 1 else 0 end), 0) as beacons, coalesce(sum(case when source <> 'beacon' and browser not in ('', 'Other') then 1 else 0 end), 0) as browser_hits")
                ->first();

            if ((int) ($rows->browser_hits ?? 0) === 0 || (int) ($rows->beacons ?? 0) > 0) {
                return false;
            }

            return $range()->where('source', 'beacon')->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
