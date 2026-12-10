<?php

namespace Elcreator\aAnalytics\Goals;

use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Rollup\Pageviews;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Documents;
use Elcreator\aAnalytics\Support\Sessions;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * Funnels from config `funnels`: ordered steps reached by one session, or by one visitor
 * within `window` seconds of the first step. Computed from the raw tables (so never further
 * back than `retention.raw_days`), then cached.
 *
 * A step is a goal key or an inline goal rule ({@see Goals::normalise()}; `label` optional).
 * Each unit (session or visitor) is walked in time order: step N+1 must happen at or after
 * step N (same second allowed, the same row never fills two steps); every occurrence of the
 * first step is tried as a start and the deepest progress counts. Events without a session
 * join the session of the same visitor that was open at their time. Visitor hashes rotate
 * daily, so a visitor window never crosses midnight (cookie mode would lift that).
 */
final class Funnels
{
    public const WINDOW_MAX = 86400;

    private const STEPS_MAX = 10;

    /** @return array<string, array{key: string, label: string, window: string|int, steps: list<array>}> valid funnels by key */
    public static function all(): array
    {
        $goals = Goals::all();
        $out = [];

        foreach ((array) Config::get('funnels', []) as $key => $raw) {
            $funnel = is_array($raw) ? self::normalise((string) $key, $raw, $goals) : null;

            if ($funnel !== null) {
                $out[$funnel['key']] = $funnel;
            }
        }

        return $out;
    }

    /** Null when the key is bad or fewer than two steps are valid. */
    public static function normalise(string $key, array $raw, array $goals): ?array
    {
        $key = strtolower(trim($key));

        if (preg_match(Goals::KEY, $key) !== 1) {
            return null;
        }

        $window = $raw['window'] ?? 'session';
        $window = is_numeric($window) ? max(1, min(self::WINDOW_MAX, (int) $window)) : 'session';
        $steps = [];

        foreach (array_slice(is_array($raw['steps'] ?? null) ? array_values($raw['steps']) : [], 0, self::STEPS_MAX) as $i => $step) {
            $goal = match (true) {
                is_string($step) => $goals[strtolower(trim($step))] ?? null,
                is_array($step) => Goals::normalise('step' . ($i + 1), $step),
                default => null,
            };

            if ($goal === null) {
                return null;
            }

            $label = is_array($step) && isset($step['label']) ? BeaconPayload::string($step['label'], 191) : '';
            $goal['label'] = $label !== '' ? $label : ($goal['label'] !== '' ? $goal['label'] : $goal['key']);
            $steps[] = $goal;
        }

        if (count($steps) < 2) {
            return null;
        }

        return ['key' => $key, 'label' => BeaconPayload::string($raw['label'] ?? '', 191) ?: $key, 'window' => $window, 'steps' => $steps];
    }

    /**
     * The funnel over `[from, to]` (whole days), cached for `funnel_cache` seconds when a cache
     * store is bound. The range is cut to the raw retention: older raw rows are gone.
     *
     * @return array{key: string, label: string, window: string|int, from: string, to: string, steps: list<array{label: string, count: int, rate: float|null, overall: float|null, drop: int}>}
     */
    public static function report(array $funnel, string $siteKey, string $from, string $to): array
    {
        $from = max($from, Runner::floor());
        $ttl = max(0, (int) Config::get('funnel_cache', 600));
        $cacheKey = 'aanalytics:funnel:' . sha1(json_encode([$funnel, $siteKey, $from, $to]));
        $cache = $ttl > 0 ? self::cache() : null;

        if ($cache !== null) {
            try {
                $hit = $cache->get($cacheKey);

                if (is_array($hit)) {
                    return $hit;
                }
            } catch (\Throwable) {
                // Compute instead.
            }
        }

        $counts = self::counts($funnel, $siteKey, $from, $to);
        $steps = [];

        foreach ($funnel['steps'] as $i => $step) {
            $count = $counts[$i];
            $previous = $i > 0 ? $counts[$i - 1] : null;
            $steps[] = [
                'label' => $step['label'],
                'count' => $count,
                'rate' => $previous === null ? null : ($previous > 0 ? round(100 * $count / $previous, 1) : 0.0),
                'overall' => $i === 0 ? null : ($counts[0] > 0 ? round(100 * $count / $counts[0], 1) : 0.0),
                'drop' => $previous === null ? 0 : $previous - $count,
            ];
        }

        $report = ['key' => $funnel['key'], 'label' => $funnel['label'], 'window' => $funnel['window'], 'from' => $from, 'to' => $to, 'steps' => $steps];

        if ($cache !== null) {
            try {
                $cache->put($cacheKey, $report, $ttl);
            } catch (\Throwable) {
                // Uncached is still right.
            }
        }

        return $report;
    }

    /** @return list<int> units that reached each step */
    public static function counts(array $funnel, string $siteKey, string $from, string $to): array
    {
        $units = self::units($funnel, $siteKey, $from, $to);
        $counts = array_fill(0, count($funnel['steps']), 0);

        foreach ($units as $occurrences) {
            $depth = self::depth($occurrences, count($funnel['steps']), $funnel['window']);

            for ($i = 0; $i < $depth; $i++) {
                $counts[$i]++;
            }
        }

        return $counts;
    }

    /**
     * Deepest step one unit reached.
     *
     * @param list<array{t: int, steps: list<int>}> $occurrences time-ordered rows, each with the steps it matches
     */
    public static function depth(array $occurrences, int $stepCount, string|int $window): int
    {
        $best = 0;

        foreach ($occurrences as $start => $first) {
            if (!in_array(0, $first['steps'], true)) {
                continue;
            }

            $used = [$start => true];
            $last = $first['t'];
            $depth = 1;

            for ($step = 1; $step < $stepCount; $step++) {
                $found = null;

                foreach ($occurrences as $j => $row) {
                    if (isset($used[$j]) || $row['t'] < $last) {
                        continue;
                    }

                    if (is_int($window) && $row['t'] - $first['t'] > $window) {
                        break;
                    }

                    if (in_array($step, $row['steps'], true)) {
                        $found = $j;
                        break;
                    }
                }

                if ($found === null) {
                    break;
                }

                $used[$found] = true;
                $last = $occurrences[$found]['t'];
                $depth++;
            }

            $best = max($best, $depth);

            if ($best === $stepCount) {
                break;
            }
        }

        return $best;
    }

    /**
     * Matching rows of the range grouped by unit, time-ordered (pageviews before events in the
     * same second, then by id).
     *
     * @return array<string, list<array{t: int, steps: list<int>}>>
     */
    private static function units(array $funnel, string $siteKey, string $from, string $to): array
    {
        [$start] = Day::bounds($from);
        [, $end] = Day::bounds($to);
        $bySession = $funnel['window'] === 'session';
        $steps = $funnel['steps'];
        $pageSteps = array_filter($steps, static fn (array $goal) => $goal['type'] === 'pageview');
        $eventSteps = array_filter($steps, static fn (array $goal) => $goal['type'] !== 'pageview');
        $rows = [];
        $visitorSessions = [];

        $hits = Pageviews::scope(DB::table('aa_hits')->where('site_key', $siteKey)->where('ts', '>=', $start)->where('ts', '<', $end))
            ->whereNotNull('visitor')
            ->select(['id', 'ts', 'doc_id', 'path', 'visitor', 'session'])
            ->orderBy('ts')
            ->orderBy('id')
            ->get();
        $templates = Goals::needTemplates($pageSteps)
            ? array_map(static fn (array $doc) => $doc['template'], Documents::meta($hits->pluck('doc_id')->map(static fn ($id) => (int) $id)->unique()->values()->all()))
            : [];

        foreach ($hits as $hit) {
            $visitor = Day::bytes($hit->visitor);
            $session = Day::bytes($hit->session);
            $t = strtotime((string) $hit->ts);

            if ($session !== null) {
                $span = $visitorSessions[$visitor][$session] ?? [$t, $t];
                $visitorSessions[$visitor][$session] = [min($span[0], $t), max($span[1], $t)];
            }

            $matched = [];

            foreach ($pageSteps as $i => $goal) {
                if (Goals::matchesPageview($goal, (int) $hit->doc_id, (string) $hit->path, $templates[(int) $hit->doc_id] ?? null)) {
                    $matched[] = $i;
                }
            }

            $unit = $bySession ? $session : $visitor;

            if ($matched !== [] && $unit !== null) {
                $rows[$unit][] = ['t' => $t, 'o' => 0, 'id' => (int) $hit->id, 'steps' => $matched];
            }
        }

        if ($eventSteps !== []) {
            $names = array_values(array_unique(array_map(static fn (array $goal) => $goal['event'], $eventSteps)));
            $events = DB::table('aa_events')
                ->where('site_key', $siteKey)
                ->where('ts', '>=', $start)
                ->where('ts', '<', $end)
                ->whereIn('name', $names)
                ->whereNotNull('visitor')
                ->select(['id', 'ts', 'name', 'props', 'visitor', 'session'])
                ->orderBy('ts')
                ->orderBy('id')
                ->get();

            foreach ($events as $event) {
                $props = $event->props !== null ? json_decode((string) $event->props, true) : null;
                $matched = [];

                foreach ($eventSteps as $i => $goal) {
                    if (Goals::matchesEvent($goal, (string) $event->name, is_array($props) ? $props : null)) {
                        $matched[] = $i;
                    }
                }

                if ($matched === []) {
                    continue;
                }

                $visitor = Day::bytes($event->visitor);
                $t = strtotime((string) $event->ts);
                $unit = $bySession ? (Day::bytes($event->session) ?? self::sessionAt($visitorSessions[$visitor] ?? [], $t)) : $visitor;

                if ($unit !== null) {
                    $rows[$unit][] = ['t' => $t, 'o' => 1, 'id' => (int) $event->id, 'steps' => $matched];
                }
            }
        }

        foreach ($rows as &$list) {
            usort($list, static fn (array $a, array $b) => [$a['t'], $a['o'], $a['id']] <=> [$b['t'], $b['o'], $b['id']]);
            $list = array_map(static fn (array $row) => ['t' => $row['t'], 'steps' => $row['steps']], $list);
        }

        return $rows;
    }

    /** The session of a visitor that was open at `$t` (started before it, active within the timeout); the latest wins. */
    private static function sessionAt(array $sessions, int $t): ?string
    {
        $best = null;
        $bestStart = null;

        foreach ($sessions as $id => [$first, $last]) {
            if ($first <= $t && $t - $last <= Sessions::TIMEOUT && ($bestStart === null || $first > $bestStart)) {
                $best = (string) $id;
                $bestStart = $first;
            }
        }

        return $best;
    }

    private static function cache(): ?object
    {
        try {
            $app = Container::getInstance();

            return $app->bound('cache') ? $app->make('cache') : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
