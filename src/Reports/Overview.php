<?php

namespace Elcreator\aAnalytics\Reports;

/**
 * Everything the overview shows for one site and period, as plain arrays: the page renders it
 * and `/overview.json` returns it. Built from the rollups only (plus {@see Query::live()}), so a
 * fresh install without any rollup still yields a complete, all-zero structure.
 */
final class Overview
{
    public const TOP = 10;

    /** @return array<string, mixed> */
    public static function build(Query $query, Period $period, ?\DateTimeInterface $now = null): array
    {
        $previous = $period->previous();
        $current = self::kpis($query->totals($period->from, $period->to));
        $before = self::kpis($query->totals($previous->from, $previous->to));

        $byDay = [];

        foreach ($query->series($period->from, $period->to) as $row) {
            $byDay[$row['day']] = $row;
        }

        $days = $period->each();
        $views = $visitors = [];

        foreach ($days as $day) {
            $views[] = $byDay[$day]['views'] ?? 0;
            $visitors[] = $byDay[$day]['visitors'] ?? 0;
        }

        $marks = [];
        $annotations = Annotations::between($query->siteKey(), $period->from, $period->to);

        foreach ($annotations as $note) {
            $marks[$note['day']][] = $note['text'];
        }

        $kpis = [];

        foreach ($current as $name => $value) {
            $kpis[$name] = ['value' => $value, 'previous' => $before[$name], 'change' => self::change($value, $before[$name])];
        }

        return [
            'site' => $query->siteKey(),
            'period' => ['from' => $period->from, 'to' => $period->to, 'preset' => $period->preset, 'days' => $period->days()],
            'previous' => ['from' => $previous->from, 'to' => $previous->to],
            'kpis' => $kpis,
            'series' => ['days' => $days, 'views' => $views, 'visitors' => $visitors],
            'marks' => $marks,
            'annotations' => $annotations,
            'pages' => $query->pages($period->from, $period->to, self::TOP),
            'sources' => $query->sources($period->from, $period->to, self::TOP, ['channel', 'ref_host']),
            'channels' => $query->channels($period->from, $period->to, self::TOP),
            'campaigns' => $query->campaigns($period->from, $period->to, self::TOP),
            'entries' => $query->entryPages($period->from, $period->to, self::TOP),
            'exits' => $query->exitPages($period->from, $period->to, self::TOP),
            'scroll' => $query->scroll($period->from, $period->to),
            'devices' => $query->devices($period->from, $period->to, ['device'], self::TOP),
            'browsers' => $query->devices($period->from, $period->to, ['browser'], self::TOP),
            'countries' => $query->countries($period->from, $period->to, self::TOP),
            'live' => $query->live(30, $now, 5),
        ];
    }

    /**
     * @param array{views: int, visitors: int, sessions: int, bounces: int, engaged_ms: int} $totals
     * @return array{visitors: int, views: int, sessions: int, engagement_s: int, bounce_rate: float}
     */
    public static function kpis(array $totals): array
    {
        $sessions = (int) ($totals['sessions'] ?? 0);
        $views = (int) ($totals['views'] ?? 0);

        return [
            'visitors' => (int) ($totals['visitors'] ?? 0),
            'views' => $views,
            'sessions' => $sessions,
            // Engaged (visible) time per session; per pageview when no session exists (DNT aggregate).
            'engagement_s' => (int) round(((int) ($totals['engaged_ms'] ?? 0)) / 1000 / max(1, $sessions > 0 ? $sessions : $views)),
            'bounce_rate' => $sessions > 0 ? round(100 * (int) ($totals['bounces'] ?? 0) / $sessions, 1) : 0.0,
        ];
    }

    /** Percent change against the previous period; null when there is nothing to compare with. */
    public static function change(int|float $now, int|float $before): ?float
    {
        if ($before == 0) {
            return null;
        }

        return round(100 * ($now - $before) / $before, 1);
    }
}
