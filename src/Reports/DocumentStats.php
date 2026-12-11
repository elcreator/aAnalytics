<?php

namespace Elcreator\aAnalytics\Reports;

use Carbon\Carbon;
use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Rollup\Pageviews;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Documents;
use Elcreator\aAnalytics\Support\Salt;
use Elcreator\aAnalytics\Support\SiteKey;
use Illuminate\Support\Facades\DB;

/**
 * Everything the document tab shows for one document, over every site key: document ids are
 * unique across an sMultisite install (one `site_content`), so the tab never needs a site switcher.
 *
 * Views, engagement, scroll depth and events come from the rollups. Sources and the 404s come
 * from raw rows, so they reach back at most `retention.raw_days`.
 */
final class DocumentStats
{
    public const WINDOWS = [7, 30, 90];

    /** The window of the detail blocks (engagement, sources, events, scroll), in days. */
    public const DETAIL_DAYS = 30;

    public const TOP = 5;

    /** @return array<string, mixed> */
    public static function build(int $docId, ?\DateTimeInterface $now = null): array
    {
        $today = Salt::day($now);
        $views = [];

        foreach (self::WINDOWS as $days) {
            $views[$days] = self::pages($docId, self::from($today, $days), $today);
        }

        $from = self::from($today, self::DETAIL_DAYS);
        $detail = $views[self::DETAIL_DAYS];
        $scroll = self::scroll($docId, $from, $today);

        return [
            'doc_id' => $docId,
            'views' => $views,
            'engagement' => [
                'engaged_s' => $detail['views'] > 0 ? (int) round($detail['engaged_ms'] / 1000 / $detail['views']) : 0,
                'bounce_rate' => $detail['entries'] > 0 ? round(100 * $detail['bounces'] / $detail['entries'], 1) : 0.0,
                'entries' => $detail['entries'],
                'exits' => $detail['exits'],
                'exit_rate' => $detail['views'] > 0 ? round(100 * $detail['exits'] / $detail['views'], 1) : 0.0,
            ],
            'scroll' => $scroll,
            'sources' => self::sources($docId, $from, $now),
            'events' => self::events($docId, $from, $today),
            'vitals' => self::vitals($docId),
            'not_found' => self::notFound($docId, $now),
        ];
    }

    /** @return array{views: int, visitors: int, entries: int, exits: int, bounces: int, engaged_ms: int} */
    public static function pages(int $docId, string $from, string $to): array
    {
        $row = DB::table(Day::table('pages'))
            ->where('doc_id', $docId)
            ->where('day', '>=', $from)
            ->where('day', '<=', $to)
            ->selectRaw('coalesce(sum(views), 0) as views, coalesce(sum(visitors), 0) as visitors, coalesce(sum(entries), 0) as entries, coalesce(sum(exits), 0) as exits, coalesce(sum(bounces), 0) as bounces, coalesce(sum(engaged_ms), 0) as engaged_ms')
            ->first();

        return array_map('intval', (array) $row);
    }

    /** @return array{views: int, bands: array<string, int>} */
    private static function scroll(int $docId, string $from, string $to): array
    {
        $row = DB::table(Day::table('pages'))
            ->where('doc_id', $docId)
            ->where('day', '>=', $from)
            ->where('day', '<=', $to)
            ->selectRaw('coalesce(sum(views), 0) as views, coalesce(sum(scroll_25), 0) as s25, coalesce(sum(scroll_50), 0) as s50, coalesce(sum(scroll_75), 0) as s75, coalesce(sum(scroll_100), 0) as s100')
            ->first();

        return Query::scrollBands($row);
    }

    /**
     * How people arrived on this document: its pageviews by channel and referrer host, from raw
     * hits (no rollup has sources per document).
     *
     * @return list<array{channel: string, ref_host: string, views: int}>
     */
    private static function sources(int $docId, string $from, ?\DateTimeInterface $now): array
    {
        $floor = (new \DateTimeImmutable(Salt::day($now)))->modify('-' . Config::rawRetentionDays() . ' days')->format('Y-m-d');

        return Pageviews::scope(DB::table('aa_hits')->where('doc_id', $docId)->where('ts', '>=', max($from, $floor) . ' 00:00:00'))
            ->selectRaw('channel, ref_host, count(*) as views')
            ->where('channel', '<>', 'internal')
            ->groupBy('channel', 'ref_host')
            ->orderByDesc('views')
            ->orderBy('channel')
            ->limit(self::TOP)
            ->get()
            ->map(static fn ($row) => ['channel' => (string) $row->channel, 'ref_host' => (string) $row->ref_host, 'views' => (int) $row->views])
            ->all();
    }

    /** @return list<array{name: string, count: int, visitors: int}> */
    private static function events(int $docId, string $from, string $to): array
    {
        return DB::table(Day::table('events'))
            ->where('doc_id', $docId)
            ->where('day', '>=', $from)
            ->where('day', '<=', $to)
            ->selectRaw('name, coalesce(sum(count), 0) as count, coalesce(sum(visitors), 0) as visitors')
            ->groupBy('name')
            ->orderByDesc('count')
            ->orderBy('name')
            ->limit(self::TOP)
            ->get()
            ->map(static fn ($row) => ['name' => (string) $row->name, 'count' => (int) $row->count, 'visitors' => (int) $row->visitors])
            ->all();
    }

    /** @return array<string, float> metric => p75 over the last 28 days (current site), empty without samples */
    private static function vitals(int $docId): array
    {
        return (new Signals(SiteKey::current()))->vitalsSummary($docId) ?? [];
    }

    /**
     * 404s that asked for a path this document used to have (an old alias or parent): every path
     * the pages rollup ever recorded for the document, except the current one, matched against raw
     * 404 server hits.
     *
     * @return array{current: string, paths: list<string>, hits: list<array{path: string, hits: int, last: string}>}
     */
    private static function notFound(int $docId, ?\DateTimeInterface $now): array
    {
        $current = Documents::currentPath($docId);
        $seen = DB::table(Day::table('pages'))
            ->where('doc_id', $docId)
            ->selectRaw('path, max(day) as last_day, sum(views) as views')
            ->groupBy('path')
            ->orderByDesc('last_day')
            ->orderByDesc('views')
            ->get();

        if ($current === '' && $seen->isNotEmpty()) {
            // Without a URL builder the newest path stands in for the current one.
            $current = (string) $seen->first()->path;
        }

        $paths = $seen->pluck('path')->map(static fn ($p) => (string) $p)->reject(static fn ($p) => $p === '' || $p === $current)->values()->all();

        if ($paths === []) {
            return ['current' => $current, 'paths' => [], 'hits' => []];
        }

        $since = Carbon::instance($now ?? Carbon::now())->subDays(Config::rawRetentionDays())->format('Y-m-d H:i:s');
        $hits = DB::table('aa_hits')
            ->where('doc_id', 0)
            ->where('source', 'server')
            ->where('status', 404)
            ->where('ts', '>=', $since)
            ->whereIn('path', array_slice($paths, 0, 200))
            ->selectRaw('path, count(*) as hits, max(ts) as last')
            ->groupBy('path')
            ->orderByDesc('hits')
            ->limit(self::TOP * 2)
            ->get()
            ->map(static fn ($row) => ['path' => (string) $row->path, 'hits' => (int) $row->hits, 'last' => substr((string) $row->last, 0, 16)])
            ->all();

        return ['current' => $current, 'paths' => $paths, 'hits' => $hits];
    }

    private static function from(string $today, int $days): string
    {
        return (new \DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
    }
}
