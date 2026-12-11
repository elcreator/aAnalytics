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
     */
    private function top(string $name, string $from, string $to, array $metrics, int $limit, array $by = []): array
    {
        $dims = Day::DIMENSIONS[$name];
        $by = $by === [] ? $dims : array_values(array_intersect($dims, $by));
        $sums = implode(', ', array_map(static fn (string $m) => "coalesce(sum({$m}), 0) as {$m}", $metrics));

        $rows = $this->range($name, $from, $to)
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
