<?php

namespace Elcreator\aAnalytics\Reports;

use Carbon\Carbon;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Rollup\Pageviews;
use Elcreator\aAnalytics\Support\SiteKey;
use Illuminate\Support\Facades\DB;

/**
 * Read side for the dashboard and agents. Date ranges come from the daily rollups (as fresh as
 * the last `aa:rollup` pass, at most ~5 minutes behind); {@see live()} reads the raw hits of the
 * last minutes. The two are separate on purpose: adding them would count the overlap twice.
 *
 * Ranges are inclusive `Y-m-d` days. Visitors over a range are the sum of daily visitors,
 * which is exact here: the visitor hash rotates daily, so nobody is the same visitor on two days.
 */
final class Query
{
    private readonly string $siteKey;

    public function __construct(?string $siteKey = null)
    {
        $this->siteKey = $siteKey !== null ? SiteKey::normalise($siteKey) : SiteKey::current();
    }

    /** @return array{views: int, visitors: int, sessions: int, bounces: int, engaged_ms: int} */
    public function totals(string $from, string $to): array
    {
        $row = $this->range('totals', $from, $to)
            ->selectRaw('coalesce(sum(views), 0) as views, coalesce(sum(visitors), 0) as visitors, coalesce(sum(sessions), 0) as sessions, coalesce(sum(bounces), 0) as bounces, coalesce(sum(engaged_ms), 0) as engaged_ms')
            ->first();

        return array_map('intval', (array) $row);
    }

    /** @return list<array{day: string, views: int, visitors: int, sessions: int}> one entry per day with data */
    public function series(string $from, string $to): array
    {
        return $this->range('totals', $from, $to)
            ->select(['day', 'views', 'visitors', 'sessions'])
            ->orderBy('day')
            ->get()
            ->map(static fn ($row) => [
                'day' => substr((string) $row->day, 0, 10),
                'views' => (int) $row->views,
                'visitors' => (int) $row->visitors,
                'sessions' => (int) $row->sessions,
            ])
            ->all();
    }

    /** @return list<array{doc_id: int, path: string, views: int, visitors: int, entries: int, bounces: int, engaged_ms: int}> */
    public function pages(string $from, string $to, int $limit = 20): array
    {
        return $this->top('pages', $from, $to, ['views', 'visitors', 'entries', 'bounces', 'engaged_ms'], $limit);
    }

    /**
     * @param list<string> $by any of channel, ref_host, utm_source, utm_medium, utm_campaign (all by default)
     * @return list<array<string, int|string>> the chosen dimensions with views, visitors, sessions
     */
    public function sources(string $from, string $to, int $limit = 20, array $by = []): array
    {
        return $this->top('sources', $from, $to, ['views', 'visitors', 'sessions'], $limit, $by);
    }

    /**
     * Landing pages: pages ordered by sessions that started on them.
     *
     * @return list<array{doc_id: int, path: string, entries: int, bounces: int, views: int}>
     */
    public function entryPages(string $from, string $to, int $limit = 20): array
    {
        return $this->top('pages', $from, $to, ['entries', 'bounces', 'views'], $limit, [], static fn ($q) => $q->where('entries', '>', 0));
    }

    /** @return list<array{doc_id: int, path: string, exits: int, views: int}> pages ordered by sessions that ended on them */
    public function exitPages(string $from, string $to, int $limit = 20): array
    {
        return $this->top('pages', $from, $to, ['exits', 'views'], $limit, [], static fn ($q) => $q->where('exits', '>', 0));
    }

    /**
     * Sessions per channel by first touch (`sessions`) and last touch (`last_sessions`).
     *
     * @return list<array{channel: string, sessions: int, last_sessions: int, views: int, visitors: int}>
     */
    public function channels(string $from, string $to, int $limit = 20): array
    {
        return $this->top('sources', $from, $to, ['sessions', 'last_sessions', 'views', 'visitors'], $limit, ['channel']);
    }

    /**
     * UTM-tagged traffic only (rows with a utm_source or utm_campaign).
     *
     * @return list<array{utm_source: string, utm_medium: string, utm_campaign: string, sessions: int, last_sessions: int, views: int}>
     */
    public function campaigns(string $from, string $to, int $limit = 20): array
    {
        return $this->top('sources', $from, $to, ['sessions', 'last_sessions', 'views'], $limit, ['utm_source', 'utm_medium', 'utm_campaign'], static fn ($q) => $q->where(static fn ($w) => $w->where('utm_source', '<>', '')->orWhere('utm_campaign', '<>', '')));
    }

    /**
     * Every document's pageview metrics over the range (all paths of a document summed; doc 0,
     * pages without a document, left out). Visitors are summed over paths and days.
     *
     * @param list<int>|null $docIds only these documents
     * @return array<int, array{views: int, visitors: int, entries: int, exits: int, bounces: int, engaged_ms: int}>
     */
    public function documents(string $from, string $to, ?array $docIds = null): array
    {
        $metrics = ['views', 'visitors', 'entries', 'exits', 'bounces', 'engaged_ms'];
        $rows = $this->range('pages', $from, $to)
            ->selectRaw('doc_id, ' . implode(', ', array_map(static fn ($m) => "coalesce(sum({$m}), 0) as {$m}", $metrics)))
            ->where('doc_id', '>', 0)
            ->when($docIds !== null, static fn ($q) => $q->whereIn('doc_id', $docIds === [] ? [0] : $docIds))
            ->groupBy('doc_id')
            ->get();
        $out = [];

        foreach ($rows as $row) {
            foreach ($metrics as $metric) {
                $out[(int) $row->doc_id][$metric] = (int) $row->{$metric};
            }
        }

        return $out;
    }

    /**
     * How far pageviews scrolled: share of pageviews per depth band (0-24, 25-49, 50-74, 75-99,
     * 100 %), from the cumulative counters of the pages rollup.
     *
     * @return array{views: int, bands: array<string, int>}
     */
    public function scroll(string $from, string $to, ?int $docId = null): array
    {
        $row = $this->range('pages', $from, $to)
            ->when($docId !== null, static fn ($q) => $q->where('doc_id', $docId))
            ->selectRaw('coalesce(sum(views), 0) as views, coalesce(sum(scroll_25), 0) as s25, coalesce(sum(scroll_50), 0) as s50, coalesce(sum(scroll_75), 0) as s75, coalesce(sum(scroll_100), 0) as s100')
            ->first();
        return self::scrollBands($row);
    }

    /**
     * @param object|null $row sums `views`, `s25`, `s50`, `s75`, `s100` of the pages rollup
     * @return array{views: int, bands: array<string, int>}
     */
    public static function scrollBands(?object $row): array
    {
        $views = (int) ($row->views ?? 0);
        $reached = [(int) ($row->s25 ?? 0), (int) ($row->s50 ?? 0), (int) ($row->s75 ?? 0), (int) ($row->s100 ?? 0)];

        return ['views' => $views, 'bands' => [
            '0' => max(0, $views - $reached[0]),
            '25' => max(0, $reached[0] - $reached[1]),
            '50' => max(0, $reached[1] - $reached[2]),
            '75' => max(0, $reached[2] - $reached[3]),
            '100' => $reached[3],
        ]];
    }

    /** @return list<string> the current site key first, then every other key that has rollups */
    public static function sites(): array
    {
        $keys = DB::table(Day::table('totals'))->distinct()->orderBy('site_key')->pluck('site_key')->map(static fn ($key) => (string) $key)->all();

        return array_values(array_unique(array_merge([SiteKey::current()], $keys)));
    }

    public function siteKey(): string
    {
        return $this->siteKey;
    }

    /**
     * @param list<string> $by any of device, browser, os, screen_class (all four by default)
     * @return list<array<string, int|string>>
     */
    public function devices(string $from, string $to, array $by = [], int $limit = 20): array
    {
        return $this->top('devices', $from, $to, ['views', 'visitors'], $limit, $by);
    }

    /** @return list<array{country: string, views: int, visitors: int}> */
    public function countries(string $from, string $to, int $limit = 20): array
    {
        return $this->top('geo', $from, $to, ['views', 'visitors'], $limit, ['country']);
    }

    /** @return list<array{name: string, doc_id: int, count: int, visitors: int, value_sum: float}> */
    public function events(string $from, string $to, int $limit = 20): array
    {
        return $this->top('events', $from, $to, ['count', 'visitors', 'value_sum'], $limit);
    }

    /** @return array<string, array{goal: string, conversions: int, visitors: int, value_sum: float}> by goal key */
    public function goals(string $from, string $to): array
    {
        $out = [];

        foreach ($this->top('goals', $from, $to, ['conversions', 'visitors', 'value_sum'], 1000) as $row) {
            $out[$row['goal']] = $row;
        }

        return $out;
    }

    /**
     * Bot traffic (beacon, server and security hits flagged as bots, plus `no-js` visitors).
     *
     * @param list<string> $by any of bot_kind, bot_name, bot_check (all three by default)
     * @param string|null $kind only this class
     * @return list<array<string, int|string>> the chosen dimensions with hits and visitors
     */
    public function bots(string $from, string $to, array $by = [], int $limit = 20, ?string $kind = null): array
    {
        return $this->top('bots', $from, $to, ['hits', 'visitors'], $limit, $by, $kind === null ? null : static fn ($q) => $q->where('bot_kind', $kind));
    }

    /** @return list<array{doc_id: int, path: string, hits: int, ai_hits: int}> pages ordered by bot hits */
    public function botPages(string $from, string $to, int $limit = 20): array
    {
        return $this->top('bot_pages', $from, $to, ['hits', 'ai_hits'], $limit);
    }

    /**
     * The last `$minutes` straight from `aa_hits`, with the rollups' pageview filter.
     *
     * @return array{views: int, visitors: int, pages: list<array{doc_id: int, path: string, views: int}>}
     */
    public function live(int $minutes = 30, ?\DateTimeInterface $now = null, int $limit = 10): array
    {
        $now = Carbon::instance($now ?? Carbon::now())->setTimezone(date_default_timezone_get());
        $since = $now->copy()->subMinutes(max(1, $minutes))->format('Y-m-d H:i:s');
        $base = fn () => Pageviews::scope(DB::table('aa_hits')->where('site_key', $this->siteKey)->where('ts', '>=', $since)->where('ts', '<=', $now->format('Y-m-d H:i:s')));

        $views = (int) $base()->count();
        $visitors = (int) $base()->whereNotNull('visitor')->distinct()->count('visitor');
        $pages = $base()
            ->selectRaw('doc_id, path, count(*) as views')
            ->groupBy('doc_id', 'path')
            ->orderByDesc('views')
            ->orderBy('path')
            ->limit($limit)
            ->get()
            ->map(static fn ($row) => ['doc_id' => (int) $row->doc_id, 'path' => (string) $row->path, 'views' => (int) $row->views])
            ->all();

        return ['views' => $views, 'visitors' => $visitors, 'pages' => $pages];
    }

    private function range(string $name, string $from, string $to)
    {
        return DB::table(Day::table($name))
            ->where('site_key', $this->siteKey)
            ->where('day', '>=', $from)
            ->where('day', '<=', $to);
    }

    /**
     * @param list<string> $metrics summed per group; the first one orders the result
     * @param list<string> $by group columns, a subset of the rollup's dimensions (all when empty)
     * @param \Closure|null $where extra row filter on the rollup query
     */
    private function top(string $name, string $from, string $to, array $metrics, int $limit, array $by = [], ?\Closure $where = null): array
    {
        $dims = Day::DIMENSIONS[$name];
        $by = $by === [] ? $dims : array_values(array_intersect($dims, $by));
        $sums = implode(', ', array_map(static fn (string $m) => "coalesce(sum({$m}), 0) as {$m}", $metrics));

        $rows = $this->range($name, $from, $to)
            ->when($where !== null, $where)
            ->selectRaw(implode(', ', $by) . ', ' . $sums)
            ->groupBy($by)
            ->orderByDesc($metrics[0])
            ->orderBy($by[0])
            ->limit(max(1, $limit))
            ->get();

        return $rows->map(static function ($row) use ($by, $metrics) {
            $out = [];

            foreach ($by as $column) {
                $out[$column] = in_array($column, ['doc_id'], true) ? (int) $row->{$column} : (string) $row->{$column};
            }

            foreach ($metrics as $metric) {
                $out[$metric] = $metric === 'value_sum' ? (float) $row->{$metric} : (int) $row->{$metric};
            }

            return $out;
        })->all();
    }
}
