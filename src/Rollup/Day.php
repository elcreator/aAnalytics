<?php

namespace Elcreator\aAnalytics\Rollup;

use Elcreator\aAnalytics\Collect\Channel;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Support\Facades\DB;

/**
 * Computes every daily rollup row of one (site, day) from the raw tables, from scratch.
 *
 * Recomputing the whole day (instead of adding new rows to old counts) is what keeps the
 * rollups exact: `visitors` is a distinct count, engagement beacons UPDATE hits already rolled
 * up, and a session's entry and bounce change as the session grows. Visitor hashes rotate
 * daily, so a day's distinct visitors summed over days is the right visitor total.
 *
 * Sessions, entries, exits and bounces come from `aa_hits.session`: the first pageview of a
 * session is its entry, the last its exit; a bounce has at most `reports.bounce_pageviews`
 * pageviews and less than `reports.bounce_engaged_s` engaged time. Sources get each session twice:
 * `sessions` for the first touch (source of the first pageview) and `last_sessions` for the last
 * touch (the last pageview that arrived from outside: not internal, not direct; else the first).
 * Pageviews without a session (DNT/GPC aggregate mode) count as views only.
 */
final class Day
{
    /** Rollup tables this class fills, by short name (`aa_<name>_daily`). */
    public const TABLES = ['totals', 'pages', 'sources', 'devices', 'geo', 'events'];

    /** @var array<string, list<string>> dimension columns per rollup */
    public const DIMENSIONS = [
        'totals' => [],
        'pages' => ['doc_id', 'path'],
        'sources' => ['channel', 'ref_host', 'utm_source', 'utm_medium', 'utm_campaign'],
        'devices' => ['device', 'browser', 'os', 'screen_class'],
        'geo' => ['country', 'lang'],
        'events' => ['name', 'doc_id'],
    ];

    /** @var array<string, list<string>> metric columns per rollup (every row carries all of them: one multi-row INSERT) */
    public const METRICS = [
        'totals' => ['views', 'visitors', 'sessions', 'bounces', 'engaged_ms'],
        'pages' => ['views', 'visitors', 'entries', 'exits', 'bounces', 'engaged_ms', 'scroll_25', 'scroll_50', 'scroll_75', 'scroll_100'],
        'sources' => ['views', 'visitors', 'sessions', 'last_sessions'],
        'devices' => ['views', 'visitors'],
        'geo' => ['views', 'visitors'],
        'events' => ['count', 'visitors', 'value_sum'],
    ];

    public static function table(string $name): string
    {
        return 'aa_' . $name . '_daily';
    }

    /** First 8 bytes of sha256 over the length-prefixed dimension values: the upsert key. */
    public static function dimHash(array $values): string
    {
        $data = '';

        foreach ($values as $value) {
            $value = (string) $value;
            $data .= strlen($value) . ':' . $value;
        }

        return substr(hash('sha256', $data, true), 0, 8);
    }

    /** @return array{0: string, 1: string} the day's `ts` bounds, [start, next day start) */
    public static function bounds(string $day): array
    {
        $next = (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');

        return [$day . ' 00:00:00', $next . ' 00:00:00'];
    }

    /** @return array<string, list<array<string, mixed>>> table name => rows ready to insert */
    public function build(string $siteKey, string $day): array
    {
        $acc = array_fill_keys(self::TABLES, []);
        $sessions = [];
        $bounceViews = Config::bouncePageviews();
        $bounceMs = Config::bounceEngagedMs();

        foreach ($this->hits($siteKey, $day) as $hit) {
            $visitor = self::bytes($hit->visitor);
            $session = self::bytes($hit->session);
            $engaged = (int) $hit->engaged_ms;

            $this->add($acc, 'totals', [], $visitor, ['views' => 1, 'engaged_ms' => $engaged]);
            $page = [(int) $hit->doc_id, (string) $hit->path];
            $this->add($acc, 'pages', $page, $visitor, ['views' => 1, 'engaged_ms' => $engaged] + self::scroll((int) $hit->scroll_pct));
            $this->add($acc, 'devices', [(string) $hit->device, (string) $hit->browser, (string) $hit->os, (string) $hit->screen_class], $visitor, ['views' => 1]);
            $this->add($acc, 'geo', [(string) $hit->country, (string) $hit->lang], $visitor, ['views' => 1]);

            $source = [(string) $hit->channel, (string) $hit->ref_host, (string) $hit->utm_source, (string) $hit->utm_medium, (string) $hit->utm_campaign];

            if ($session === null) {
                $this->add($acc, 'sources', $source, $visitor, ['views' => 1]);

                continue;
            }

            // Pageviews are credited to the session's first touch.
            if (!isset($sessions[$session])) {
                $sessions[$session] = ['page' => $page, 'exit' => $page, 'source' => $source, 'last' => $source, 'views' => 0, 'engaged' => 0];
            } elseif (!in_array((string) $hit->channel, [Channel::INTERNAL, Channel::DIRECT, ''], true)) {
                $sessions[$session]['last'] = $source;
            }

            $sessions[$session]['views']++;
            $sessions[$session]['engaged'] += $engaged;
            $sessions[$session]['exit'] = $page;
            $this->add($acc, 'sources', $sessions[$session]['source'], $visitor, ['views' => 1]);
        }

        foreach ($sessions as $session) {
            $bounce = $session['views'] <= $bounceViews && ($bounceMs === 0 || $session['engaged'] < $bounceMs) ? 1 : 0;
            $this->add($acc, 'totals', [], null, ['sessions' => 1, 'bounces' => $bounce]);
            $this->add($acc, 'pages', $session['page'], null, ['entries' => 1, 'bounces' => $bounce]);
            $this->add($acc, 'pages', $session['exit'], null, ['exits' => 1]);
            $this->add($acc, 'sources', $session['source'], null, ['sessions' => 1]);
            $this->add($acc, 'sources', $session['last'], null, ['last_sessions' => 1]);
        }

        foreach ($this->events($siteKey, $day) as $event) {
            $this->add($acc, 'events', [(string) $event->name, (int) $event->doc_id], self::bytes($event->visitor), [
                'count' => 1,
                'value_sum' => $event->value === null ? 0.0 : (float) $event->value,
            ]);
        }

        $rows = [];

        foreach ($acc as $name => $groups) {
            $rows[self::table($name)] = [];

            foreach ($groups as $hash => $group) {
                $row = ['day' => $day, 'site_key' => $siteKey, 'dim_hash' => $hash] + array_combine(self::DIMENSIONS[$name], $group['dims']);

                foreach (self::METRICS[$name] as $metric) {
                    $row[$metric] = $metric === 'visitors' ? count($group['visitors']) : ($group['metrics'][$metric] ?? 0);
                }

                $rows[self::table($name)][] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, array<string, array{dims: list<scalar>, metrics: array<string, int|float>, visitors?: array<string, true>}>> $acc
     * @param list<scalar> $dims
     * @param array<string, int|float> $metrics
     */
    private function add(array &$acc, string $name, array $dims, ?string $visitor, array $metrics): void
    {
        $hash = self::dimHash($dims);

        if (!isset($acc[$name][$hash])) {
            $acc[$name][$hash] = ['dims' => $dims, 'metrics' => [], 'visitors' => []];
        }

        foreach ($metrics as $metric => $value) {
            $acc[$name][$hash]['metrics'][$metric] = ($acc[$name][$hash]['metrics'][$metric] ?? 0) + $value;
        }

        if ($visitor !== null) {
            $acc[$name][$hash]['visitors'][$visitor] = true;
        }
    }

    /** @return array<string, int> the cumulative scroll-depth counters one pageview adds */
    public static function scroll(int $pct): array
    {
        $out = [];

        foreach ([25, 50, 75, 100] as $depth) {
            if ($pct >= $depth) {
                $out['scroll_' . $depth] = 1;
            }
        }

        return $out;
    }

    private function hits(string $siteKey, string $day): iterable
    {
        [$from, $to] = self::bounds($day);

        $query = DB::table('aa_hits')
            ->select(['id', 'doc_id', 'path', 'visitor', 'session', 'channel', 'ref_host', 'utm_source', 'utm_medium', 'utm_campaign', 'device', 'browser', 'os', 'screen_class', 'country', 'lang', 'engaged_ms', 'scroll_pct'])
            ->where('site_key', $siteKey)
            ->where('ts', '>=', $from)
            ->where('ts', '<', $to);

        return Pageviews::scope($query)->orderBy('id')->cursor();
    }

    private function events(string $siteKey, string $day): iterable
    {
        [$from, $to] = self::bounds($day);

        return DB::table('aa_events')
            ->select(['id', 'name', 'doc_id', 'visitor', 'value'])
            ->where('site_key', $siteKey)
            ->where('ts', '>=', $from)
            ->where('ts', '<', $to)
            ->orderBy('id')
            ->cursor();
    }

    /** A binary column as a string (some PDO drivers hand back a stream); null or empty is none. */
    public static function bytes(mixed $value): ?string
    {
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
