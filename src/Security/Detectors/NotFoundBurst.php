<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\ScoreDelta;
use Elcreator\aAnalytics\Security\Sensors;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Support\Facades\DB;

/**
 * Many real 404s from one IP inside a window (enumeration of aliases that do not exist). When
 * the sensors attached a visitor hash, the share of 404s among that visitor's server hits in
 * the window must reach `not_found_ratio` as well, so a busy client that follows a few dead
 * links is not a burst.
 */
final class NotFoundBurst extends AbstractDetector
{
    public const NAME = 'not_found_burst';

    public const WEIGHT = 15;

    public const KINDS = [Sensors::NOT_FOUND, Sensors::PROBE];

    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        $window = (int) Config::securityThreshold('not_found_window');
        $rows = self::crossed($signals, $batch, self::KINDS, $window, (int) Config::securityThreshold('not_found_count'));

        if ($rows === null) {
            return null;
        }

        $ratio = self::ratio($rows, $window);

        if ($ratio !== null && $ratio < Config::securityThreshold('not_found_ratio')) {
            return null;
        }

        return $this->delta($signals, $this->weight(), 'burst', ['window_count' => count($rows), 'window' => $window] + ($ratio !== null ? ['ratio' => round($ratio, 2)] : []));
    }

    /**
     * 404s / all server hits of the visitors seen in the window; null without a visitor hash
     * (DNT) or without hits to compare with.
     *
     * @param list<\Elcreator\aAnalytics\Security\Signal> $rows
     */
    private static function ratio(array $rows, int $window): ?float
    {
        $visitors = array_values(array_unique(array_filter(array_map(static fn ($s) => $s->visitor(), $rows))));

        if ($visitors === []) {
            return null;
        }

        $last = $rows[array_key_last($rows)];
        $since = date('Y-m-d H:i:s', $last->timestamp() - $window);

        try {
            $counts = DB::table('aa_hits')
                ->whereIn('visitor', array_map('hex2bin', $visitors))
                ->where('source', '<>', 'beacon')
                ->where('ts', '>=', $since)
                ->selectRaw('count(*) as hits, coalesce(sum(case when status = 404 then 1 else 0 end), 0) as missing')
                ->first();
        } catch (\Throwable) {
            return null;
        }

        $hits = (int) ($counts->hits ?? 0);

        return $hits > 0 ? (int) $counts->missing / $hits : null;
    }
}
