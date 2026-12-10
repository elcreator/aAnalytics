<?php

namespace Elcreator\aAnalytics\Reports;

use Elcreator\aAnalytics\Support\Documents;

/**
 * Document-aware reports: pageviews grouped by Evo document, parent, template or TV value, and
 * the document tree with subtree totals. Built from the pages rollup (summed per `doc_id`) and
 * mapped to the documents at read time, so moving a document or changing its template regroups
 * its whole history.
 *
 * Every row: `key`, `label`, `docs` (documents in the group), and the summed metrics. Visitors
 * are summed over documents and days, so a group's visitors may count one person more than once.
 */
final class Content
{
    public const GROUPS = ['document', 'parent', 'template', 'tv'];

    public const METRICS = ['views', 'visitors', 'entries', 'exits', 'bounces', 'engaged_ms'];

    /**
     * @param string $group one of {@see GROUPS}
     * @param string $tv the TV name when grouping by TV
     * @return list<array<string, int|string>> ordered by views
     */
    public static function grouped(Query $query, Period $period, string $group, string $tv = '', int $limit = 50): array
    {
        $docs = $query->documents($period->from, $period->to);

        if ($docs === []) {
            return [];
        }

        $ids = array_keys($docs);
        $meta = Documents::meta($ids);
        $groups = [];

        if ($group === 'tv') {
            $values = Documents::tvValues($tv, $ids);

            if ($values === null) {
                return [];
            }

            foreach ($docs as $id => $metrics) {
                foreach ($values[$id] ?? [''] as $value) {
                    self::add($groups, $value, $value, $metrics);
                }
            }
        } elseif ($group === 'template') {
            $names = Documents::templates(array_column($meta, 'template'));

            foreach ($docs as $id => $metrics) {
                $template = $meta[$id]['template'] ?? -1;
                self::add($groups, (string) $template, $template < 0 ? '' : ($names[$template] ?? '#' . $template), $metrics);
            }
        } elseif ($group === 'parent') {
            $parents = [];

            foreach ($ids as $id) {
                $parents[$id] = $meta[$id]['parent'] ?? Documents::parent($id);
            }

            $parentMeta = Documents::meta(array_values($parents));

            foreach ($docs as $id => $metrics) {
                $parent = $parents[$id];
                self::add($groups, (string) $parent, $parent === 0 ? '' : ($parentMeta[$parent]['title'] ?? '#' . $parent), $metrics);
            }
        } else {
            foreach ($docs as $id => $metrics) {
                self::add($groups, (string) $id, $meta[$id]['title'] ?? '#' . $id, $metrics);
            }
        }

        return self::sorted($groups, $limit);
    }

    /**
     * One level of the document tree: the parent itself (`own`, its own pageviews) and each child
     * with its pageviews plus those of every descendant (`subtree`). Documents that have views but
     * no longer exist under the parent are not listed.
     *
     * @return array{parent: int, title: string, trail: list<array{id: int, title: string}>, own: array<string, int>, children: list<array<string, mixed>>}
     */
    public static function tree(Query $query, Period $period, int $parent = 0): array
    {
        $docs = $query->documents($period->from, $period->to);
        $children = Documents::children($parent);
        $byChild = [];

        foreach ($children as $child) {
            $byChild[$child['id']] = ['id' => $child['id'], 'title' => $child['title'], 'isfolder' => $child['isfolder'], 'own' => self::zero(), 'subtree' => self::zero(), 'docs' => 0];
        }

        foreach ($docs as $id => $metrics) {
            $chain = array_merge([$id], Documents::ancestors($id));
            $position = array_search($parent, $chain, true);
            $hit = $parent === 0 ? end($chain) : ($position !== false && $position > 0 ? $chain[$position - 1] : null);

            if ($id === $parent || $hit === null || !isset($byChild[$hit])) {
                continue;
            }

            foreach (self::METRICS as $metric) {
                $byChild[$hit]['subtree'][$metric] += $metrics[$metric];

                if ($id === $hit) {
                    $byChild[$hit]['own'][$metric] += $metrics[$metric];
                }
            }

            $byChild[$hit]['docs']++;
        }

        $rows = array_values($byChild);
        usort($rows, static fn ($a, $b) => [$b['subtree']['views'], $a['title']] <=> [$a['subtree']['views'], $b['title']]);

        $trail = [];

        foreach (array_reverse(array_merge($parent > 0 ? [$parent] : [], Documents::ancestors($parent))) as $id) {
            $trail[] = ['id' => $id, 'title' => ''];
        }

        $titles = Documents::meta(array_column($trail, 'id'));

        foreach ($trail as $i => $crumb) {
            $trail[$i]['title'] = $titles[$crumb['id']]['title'] ?? '#' . $crumb['id'];
        }

        return [
            'parent' => $parent,
            'title' => $parent === 0 ? '' : ($titles[$parent]['title'] ?? '#' . $parent),
            'trail' => $trail,
            'own' => $docs[$parent] ?? self::zero(),
            'children' => $rows,
        ];
    }

    /** @return array<string, int> */
    private static function zero(): array
    {
        return array_fill_keys(self::METRICS, 0);
    }

    private static function add(array &$groups, string $key, string $label, array $metrics): void
    {
        $groups[$key] ??= ['key' => $key, 'label' => $label, 'docs' => 0] + self::zero();
        $groups[$key]['docs']++;

        foreach (self::METRICS as $metric) {
            $groups[$key][$metric] += $metrics[$metric] ?? 0;
        }
    }

    private static function sorted(array $groups, int $limit): array
    {
        $rows = array_values($groups);
        usort($rows, static fn ($a, $b) => [$b['views'], $a['label'], $a['key']] <=> [$a['views'], $b['label'], $b['key']]);

        return array_slice($rows, 0, max(1, $limit));
    }
}
