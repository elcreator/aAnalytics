<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\ScoreDelta;
use Elcreator\aAnalytics\Security\Sensors;
use Illuminate\Support\Facades\DB;

/**
 * Requests carrying a listed spam referrer. {@see suspects()} is the other half: referrer hosts
 * whose visits never engage, for cleaning the sources report (no IP, so no score).
 */
final class ReferrerSpam extends AbstractDetector
{
    public const NAME = 'referrer_spam';

    public const WEIGHT = 10;

    public const HALF_LIFE = 7 * 86400;

    public const KINDS = [Sensors::REFERRER];

    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        return $this->delta($signals, $this->weight(), 'listed', ['hosts' => implode(',', self::values($signals, 'host'))]);
    }

    /**
     * Referrer hosts with at least `$minHits` beacon pageviews in the range and not one engaged
     * pageview (no engagement time, no scroll): referrer spam or a bot faking referrers.
     *
     * @return list<array{host: string, hits: int}>
     */
    public static function suspects(string $siteKey, string $fromDay, string $toDay, int $minHits = 5): array
    {
        try {
            return DB::table('aa_hits')
                ->where('site_key', $siteKey)
                ->where('source', 'beacon')
                ->where('ref_host', '<>', '')
                ->where('ts', '>=', $fromDay . ' 00:00:00')
                ->where('ts', '<=', $toDay . ' 23:59:59')
                ->groupBy('ref_host')
                ->selectRaw('ref_host, count(*) as hits, coalesce(sum(case when engaged_ms > 0 or scroll_pct > 0 then 1 else 0 end), 0) as engaged')
                ->havingRaw('count(*) >= ?', [max(1, $minHits)])
                ->havingRaw('coalesce(sum(case when engaged_ms > 0 or scroll_pct > 0 then 1 else 0 end), 0) = 0')
                ->orderByDesc('hits')
                ->get()
                ->map(static fn ($row) => ['host' => (string) $row->ref_host, 'hits' => (int) $row->hits])
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
