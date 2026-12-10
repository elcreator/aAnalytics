<?php

namespace Elcreator\aAnalytics\Contract;

use Carbon\Carbon;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Salt;
use Illuminate\Support\Facades\DB;

/**
 * Yesterday's aggregates as string events for other packages (aDataForSeo, aCloudflare), one
 * pair per site, dispatched as `dispatch($name, [$payload])`:
 *
 * - `aAnalytics.PageStats`: `{site_key, day, totals: {views, visitors, sessions, bounces,
 *   engaged_ms}, pages: list<{doc_id, path, views, visitors, entries, bounces, engaged_ms}>}`
 * - `aAnalytics.NotFoundReport`: `{site_key, day, items: list<{path, hits, bots, referrers}>}`
 *   ({@see Signals::notFoundReport()})
 *
 * A day is sent once (watermark `report:daily` in `aa_rollup_state`), after a rollup pass.
 */
final class DailyReports
{
    public const STATE = 'report:daily';

    public const PAGES = 100;

    /** @return array{day: string, sites: int, sent: bool} */
    public function run(?string $day = null, bool $force = false, ?\DateTimeInterface $now = null): array
    {
        $now ??= Carbon::now();
        $day ??= (new \DateTimeImmutable(Salt::day($now)))->modify('-1 day')->format('Y-m-d');
        $last = DB::table(Runner::STATE)->where('name', self::STATE)->value('last_ts');

        if (!$force && $last !== null && substr((string) $last, 0, 10) >= $day) {
            return ['day' => $day, 'sites' => 0, 'sent' => false];
        }

        if (!app()->bound('events')) {
            return ['day' => $day, 'sites' => 0, 'sent' => false];
        }

        (new Runner())->run($now);

        $events = app('events');
        $sites = Query::sites();
        $from = new \DateTimeImmutable($day . ' 00:00:00');
        $to = new \DateTimeImmutable($day . ' 23:59:59');

        foreach ($sites as $siteKey) {
            $query = new Query($siteKey);

            self::send($events, Events::PAGE_STATS, [
                'site_key' => $siteKey,
                'day' => $day,
                'totals' => $query->totals($day, $day),
                'pages' => $query->pages($day, $day, self::PAGES),
            ]);

            self::send($events, Events::NOT_FOUND_REPORT, [
                'site_key' => $siteKey,
                'day' => $day,
                'items' => (new Signals($siteKey))->notFoundReport($from, $to),
            ]);
        }

        if ($last === null || substr((string) $last, 0, 10) < $day) {
            DB::table(Runner::STATE)->updateOrInsert(['name' => self::STATE], ['last_ts' => $day . ' 00:00:00', 'updated_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        }

        return ['day' => $day, 'sites' => count($sites), 'sent' => true];
    }

    /** A consumer that throws loses its own copy only: the other sites and the watermark go on. */
    private static function send(object $events, string $name, array $payload): void
    {
        try {
            $events->dispatch($name, [$payload]);
        } catch (\Throwable) {
            // The consumer's failure is its own.
        }
    }
}
