<?php

namespace Elcreator\aAnalytics\Reports;

use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Contract\Edge;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Documents;
use Elcreator\aAnalytics\Support\Manager;
use Elcreator\aAnalytics\Support\WebVitals;
use Illuminate\Support\Facades\DB;

/**
 * The Vitals tab. p75 does not add up across days, devices or pages, so:
 *
 * - the daily trend reads the exact per-day rows of `aa_vitals_daily` (kept indefinitely);
 * - everything pooled over the period (summary, by document / template / device, worst pages,
 *   images slowing pages) reads the raw `aa_vitals` samples, so it reaches back at most
 *   `retention.raw_days` (`from` says where it starts when the period is longer).
 *
 * "Images slowing pages" ranks LCP resources by slow page loads (LCP above "good") in which
 * they were the LCP element, with an action per integration: aCloudflare's image resizing
 * (`cfImage`, aCloudflare Part 3) and aIMage's optimiser, each only when installed.
 */
final class Vitals
{
    public const GROUPS = ['document', 'template', 'device'];

    public const DEVICES = ['desktop', 'mobile', 'tablet'];

    /** aIMage's service provider: present means the "optimise in aIMage" link is offered. */
    public const AIMAGE_PROVIDER = 'Elcreator\aIMage\aIMageServiceProvider';

    public const AIMAGE_MODULE = 'aIMage';

    /**
     * @return array{metric: string, device: string, group: string, from: string, clamped: bool, summary: array<string, array>, trend: array{days: list<string>, p75: list<float|null>}, groups: list<array>, worst: list<array>, images: list<array>, cloudflare: ?string, aimage: ?string}
     */
    public static function build(Query $query, Period $period, ?string $metric = null, ?string $device = null, ?string $group = null): array
    {
        $metric = in_array($metric, BeaconPayload::METRICS, true) ? $metric : 'LCP';
        $device = in_array($device, self::DEVICES, true) ? $device : '';
        $group = in_array($group, self::GROUPS, true) ? $group : 'document';
        $from = max($period->from, Runner::floor());
        $pool = self::pool($query->siteKey(), $from, $period->to, $metric, $device);
        $min = Config::vitalsMinSamples();

        return [
            'metric' => $metric,
            'device' => $device,
            'group' => $group,
            'from' => $from,
            'clamped' => $from > $period->from,
            'summary' => self::summary($pool['metrics']),
            'trend' => self::trend($query->siteKey(), $period, $metric, $device),
            'groups' => self::groups($pool['pages'], $pool['devices'], $group, $metric),
            'worst' => self::worst($pool['pages'], $pool['lcp'], $metric, $min, 20, $pool['inp']),
            'images' => self::images($pool['resources'], $min),
            'cloudflare' => self::cloudflareUrl(),
            'aimage' => self::aimageUrl(),
        ];
    }

    /**
     * One pass over the raw samples of the range.
     *
     * @return array{metrics: array<string, list<float>>, pages: array<string, array>, devices: array<string, list<float>>, lcp: array<string, list<array>>, inp: array<string, list<string>>, resources: array<string, array>}
     *         pages and devices hold samples of `$metric` only; lcp holds LCP attributions and inp
     *         INP target selectors per page
     */
    public static function pool(string $siteKey, string $from, string $to, string $metric, string $device = ''): array
    {
        $out = ['metrics' => [], 'pages' => [], 'devices' => [], 'lcp' => [], 'inp' => [], 'resources' => []];
        $end = (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d');

        $samples = DB::table('aa_vitals')
            ->select(['metric', 'device', 'doc_id', 'path', 'value', 'attribution'])
            ->where('site_key', $siteKey)
            ->where('ts', '>=', $from . ' 00:00:00')
            ->where('ts', '<', $end . ' 00:00:00')
            ->when($device !== '', static fn ($q) => $q->where('device', $device))
            ->orderBy('id')
            ->cursor();

        foreach ($samples as $row) {
            $m = (string) $row->metric;
            $value = (float) $row->value;
            $out['metrics'][$m][] = $value;
            $page = (int) $row->doc_id . "\0" . (string) $row->path;

            if ($m === $metric) {
                $out['pages'][$page] ??= ['doc_id' => (int) $row->doc_id, 'path' => (string) $row->path, 'values' => []];
                $out['pages'][$page]['values'][] = $value;
                $out['devices'][(string) $row->device][] = $value;
            }

            $at = $row->attribution !== null && in_array($m, ['LCP', 'INP'], true) ? json_decode((string) $row->attribution, true) : null;

            if (!is_array($at)) {
                continue;
            }

            if ($m === 'INP') {
                if (is_string($at['sel'] ?? null) && $at['sel'] !== '') {
                    $out['inp'][$page][] = $at['sel'];
                }

                continue;
            }

            $out['lcp'][$page][] = $at;

            $url = (string) ($at['url'] ?? '');

            if ($url === '' || $url === 'data:') {
                continue;
            }

            $out['resources'][$url] ??= ['url' => $url, 'values' => [], 'slow' => 0, 'pages' => [], 'attributions' => []];
            $out['resources'][$url]['values'][] = $value;
            $out['resources'][$url]['slow'] += WebVitals::rating('LCP', $value) === WebVitals::GOOD ? 0 : 1;
            $out['resources'][$url]['pages'][$page] = ['doc_id' => (int) $row->doc_id, 'path' => (string) $row->path];
            $out['resources'][$url]['attributions'][] = $at;
        }

        return $out;
    }

    /**
     * @param array<string, list<float>> $metrics
     * @return array<string, array{p75: ?float, samples: int, good: float, needs_improvement: float, poor: float, rating: string}>
     */
    public static function summary(array $metrics): array
    {
        $out = [];

        foreach (BeaconPayload::METRICS as $metric) {
            $values = $metrics[$metric] ?? [];
            $counts = [WebVitals::GOOD => 0, WebVitals::NEEDS_IMPROVEMENT => 0, WebVitals::POOR => 0];

            foreach ($values as $value) {
                $counts[WebVitals::rating($metric, $value)]++;
            }

            $n = count($values);
            $p75 = WebVitals::p75($values);
            $out[$metric] = [
                'p75' => $p75,
                'samples' => $n,
                'good' => $n > 0 ? round(100 * $counts[WebVitals::GOOD] / $n, 1) : 0.0,
                'needs_improvement' => $n > 0 ? round(100 * $counts[WebVitals::NEEDS_IMPROVEMENT] / $n, 1) : 0.0,
                'poor' => $n > 0 ? round(100 * $counts[WebVitals::POOR] / $n, 1) : 0.0,
                'rating' => $p75 === null ? '' : WebVitals::rating($metric, $p75),
            ];
        }

        return $out;
    }

    /**
     * Per-day site p75 from the rollups (device `*` unless one is chosen); null on a day without samples.
     *
     * @return array{days: list<string>, p75: list<float|null>}
     */
    public static function trend(string $siteKey, Period $period, string $metric, string $device = ''): array
    {
        $byDay = DB::table(Day::table('vitals'))
            ->where('site_key', $siteKey)
            ->where('day', '>=', $period->from)
            ->where('day', '<=', $period->to)
            ->where('metric', $metric)
            ->where('device', $device !== '' ? $device : Day::ALL)
            ->where('path', Day::ALL)
            ->pluck('p75', 'day')
            ->mapWithKeys(static fn ($p75, $day) => [substr((string) $day, 0, 10) => (float) $p75])
            ->all();

        $days = $period->each();

        return ['days' => $days, 'p75' => array_map(static fn (string $day) => $byDay[$day] ?? null, $days)];
    }

    /**
     * p75 of the chosen metric per document, template or device, slowest first.
     *
     * @return list<array{key: string, label: string, p75: float, samples: int, rating: string}>
     */
    public static function groups(array $pages, array $devices, string $group, string $metric, int $limit = 50): array
    {
        $buckets = [];

        if ($group === 'device') {
            foreach ($devices as $device => $values) {
                $buckets[$device] = ['label' => $device, 'values' => $values];
            }
        } else {
            $ids = array_values(array_unique(array_filter(array_map(static fn ($page) => $page['doc_id'], $pages))));
            $meta = Documents::meta($ids);
            $names = $group === 'template' ? Documents::templates(array_column($meta, 'template')) : [];

            foreach ($pages as $page) {
                $id = $page['doc_id'];

                if ($group === 'template') {
                    $template = $meta[$id]['template'] ?? -1;
                    $key = (string) $template;
                    $label = $template < 0 ? '' : ($names[$template] ?? '#' . $template);
                } else {
                    $key = $id > 0 ? (string) $id : $page['path'];
                    $label = $id > 0 ? ($meta[$id]['title'] ?? $page['path']) : $page['path'];
                }

                $buckets[$key] ??= ['label' => $label, 'values' => []];
                array_push($buckets[$key]['values'], ...$page['values']);
            }
        }

        $rows = [];

        foreach ($buckets as $key => $bucket) {
            if ($bucket['values'] === []) {
                continue;
            }

            $p75 = WebVitals::p75($bucket['values']);
            $rows[] = ['key' => (string) $key, 'label' => $bucket['label'], 'p75' => $p75, 'samples' => count($bucket['values']), 'rating' => WebVitals::rating($metric, $p75)];
        }

        usort($rows, static fn (array $a, array $b) => [$b['p75'], $b['samples'], $a['key']] <=> [$a['p75'], $a['samples'], $b['key']]);

        return array_slice($rows, 0, $limit);
    }

    /**
     * Pages by p75 of the metric (at least `$min` samples), each with its most frequent LCP resource
     * and its most frequent slowest-interaction target (`inp`, a CSS selector; '' when unknown).
     *
     * @param array<string, list<string>> $inp
     * @return list<array{doc_id: int, path: string, p75: float, samples: int, rating: string, lcp: array, inp: string}>
     */
    public static function worst(array $pages, array $lcp, string $metric, int $min, int $limit = 20, array $inp = []): array
    {
        $rows = [];

        foreach ($pages as $key => $page) {
            if (count($page['values']) < $min) {
                continue;
            }

            $p75 = WebVitals::p75($page['values']);
            $rows[] = [
                'doc_id' => $page['doc_id'],
                'path' => $page['path'],
                'p75' => $p75,
                'samples' => count($page['values']),
                'rating' => WebVitals::rating($metric, $p75),
                'lcp' => Day::lcpResource($lcp[$key] ?? []),
                'inp' => self::mostFrequent($inp[$key] ?? []),
            ];
        }

        usort($rows, static fn (array $a, array $b) => [$b['p75'], $b['samples'], $a['path']] <=> [$a['p75'], $a['samples'], $b['path']]);

        return array_slice($rows, 0, $limit);
    }

    /**
     * LCP resources by impact: slow page loads (LCP not "good") in which they were the LCP element.
     *
     * @return list<array{url: string, element: string, slow: int, samples: int, p75: float, pages: int, top_page: array, bytes: int, width: int, natural_width: int, actions: list<array{kind: string, url: string, width: int}>}>
     */
    public static function images(array $resources, int $min, int $limit = 20): array
    {
        $rows = [];
        $cloudflare = self::cloudflareUrl();
        $aimage = self::aimageUrl();

        foreach ($resources as $resource) {
            if (count($resource['values']) < $min || $resource['slow'] === 0) {
                continue;
            }

            $lcp = Day::lcpResource($resource['attributions']);
            // Twice the rendered width covers 2x screens; never wider than the original.
            $target = $lcp['width'] > 0 ? ($lcp['natural_width'] > 0 ? min(2 * $lcp['width'], $lcp['natural_width']) : 2 * $lcp['width']) : 0;
            $actions = [];

            if ($cloudflare !== null) {
                $actions[] = ['kind' => 'cfimage', 'url' => $cloudflare, 'width' => $target];
            }

            if ($aimage !== null) {
                $actions[] = ['kind' => 'aimage', 'url' => $aimage . '?' . http_build_query(['image' => $resource['url'], 'width' => $target]), 'width' => $target];
            }

            $rows[] = [
                'url' => $resource['url'],
                'element' => $lcp['element'],
                'slow' => $resource['slow'],
                'samples' => count($resource['values']),
                'p75' => WebVitals::p75($resource['values']),
                'pages' => count($resource['pages']),
                'top_page' => reset($resource['pages']),
                'bytes' => $lcp['bytes'],
                'width' => $lcp['width'],
                'natural_width' => $lcp['natural_width'],
                'actions' => $actions,
            ];
        }

        usort($rows, static fn (array $a, array $b) => [$b['slow'], $b['p75'], $a['url']] <=> [$a['slow'], $a['p75'], $b['url']]);

        return array_slice($rows, 0, $limit);
    }

    /** @param list<string> $values the most frequent value (ties: the first seen), '' for none */
    private static function mostFrequent(array $values): string
    {
        $counts = array_count_values($values);

        return $counts === [] ? '' : (string) array_search(max($counts), $counts, true);
    }

    /** aCloudflare's module (image resizing via `cfImage`), when its edge contract is bound. */
    public static function cloudflareUrl(): ?string
    {
        return Edge::get() !== null ? Manager::siblingModuleUrl(BotTraffic::CLOUDFLARE_MODULE) : null;
    }

    /** aIMage's module, when the package is installed. */
    public static function aimageUrl(): ?string
    {
        try {
            return class_exists(self::AIMAGE_PROVIDER) ? Manager::siblingModuleUrl(self::AIMAGE_MODULE) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** A value for display: ms rounded, CLS with three decimals. */
    public static function format(string $metric, ?float $value): string
    {
        if ($value === null) {
            return '–';
        }

        return $metric === 'CLS' ? number_format($value, 3, '.', '') : number_format($value, 0, '.', ' ') . ' ms';
    }
}
