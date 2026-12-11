<?php

namespace Elcreator\aAnalytics\Reports;

use Elcreator\aAnalytics\Goals\Funnels;
use Elcreator\aAnalytics\Goals\Goals;

/** The Goals tab's data, shared by the page, its JSON, agents and exports. */
final class GoalReport
{
    /** @return array{sessions: int, goals: list<array>, funnels: list<array>} */
    public static function build(Query $query, Period $period): array
    {
        // A worker-mode runtime keeps statics between requests: read the goals fresh.
        Goals::reset();
        $stats = $query->goals($period->from, $period->to);
        $sessions = $query->totals($period->from, $period->to)['sessions'];
        $rows = [];

        foreach (Goals::all() as $key => $goal) {
            $stat = $stats[$key] ?? ['conversions' => 0, 'visitors' => 0, 'value_sum' => 0.0];
            $rows[] = [
                'key' => $key,
                'label' => $goal['label'] !== '' ? $goal['label'] : $key,
                'type' => $goal['type'],
                'rule' => Goals::describe($goal),
                'source' => $goal['source'],
                'id' => $goal['id'],
                'conversions' => (int) $stat['conversions'],
                'visitors' => (int) $stat['visitors'],
                'value_sum' => (float) $stat['value_sum'],
                // Pageview goals count once per session, so this is a session conversion rate for them.
                'rate' => $sessions > 0 ? round(100 * $stat['conversions'] / $sessions, 2) : null,
            ];
        }

        $funnels = [];

        foreach (Funnels::all() as $funnel) {
            $funnels[] = Funnels::report($funnel, $query->siteKey(), $period->from, $period->to);
        }

        return ['sessions' => $sessions, 'goals' => $rows, 'funnels' => $funnels];
    }
}
