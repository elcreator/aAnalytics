<?php

namespace Elcreator\aAnalytics\Support;

/**
 * Web vitals arithmetic shared by intake, rollups, reports and the contract: ratings by the
 * published thresholds, the nearest-rank 75th percentile, and the attribution keys kept per metric.
 */
final class WebVitals
{
    /** metric => [good up to, needs improvement up to]; above is poor (web.dev thresholds). */
    public const THRESHOLDS = [
        'LCP' => [2500, 4000],
        'INP' => [200, 500],
        'CLS' => [0.1, 0.25],
        'FCP' => [1800, 3000],
        'TTFB' => [800, 1800],
    ];

    public const GOOD = 'good';

    public const NEEDS_IMPROVEMENT = 'needs-improvement';

    public const POOR = 'poor';

    /** Element kinds of an LCP attribution: an image element, an SVG image, a video poster, a CSS background, text. */
    public const ELEMENTS = ['img', 'image', 'video', 'background', 'text'];

    public static function rating(string $metric, float $value): string
    {
        [$good, $poor] = self::THRESHOLDS[$metric] ?? [INF, INF];

        return match (true) {
            $value <= $good => self::GOOD,
            $value <= $poor => self::NEEDS_IMPROVEMENT,
            default => self::POOR,
        };
    }

    /**
     * Nearest-rank 75th percentile: the value at rank ceil(0.75 n) of the sorted samples (the
     * rank {@see \Elcreator\aAnalytics\Contract\Signals::vitalsSummary()} reads in SQL).
     *
     * @param list<int|float> $values
     */
    public static function p75(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values, SORT_NUMERIC);

        return (float) $values[(int) ceil(0.75 * count($values)) - 1];
    }

    /**
     * What is kept of a beacon's attribution, whatever the client sent. LCP: `el` element kind
     * (see {@see ELEMENTS}), `url` resource without query or fragment (`data:` URIs become
     * `data:`), `bytes` transfer size, `w`/`h` rendered and `nw` natural width in px. INP: `sel`
     * the target's CSS selector, `ev` the event type. Other metrics keep nothing.
     *
     * @param array<string, scalar|null>|null $raw
     * @return array<string, int|string>|null
     */
    public static function attribution(string $metric, ?array $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        $out = match ($metric) {
            'LCP' => self::lcp($raw),
            'INP' => array_filter([
                'sel' => self::text($raw['sel'] ?? null, 200),
                'ev' => preg_match('/^[a-z]{1,32}$/', (string) ($raw['ev'] ?? '')) === 1 ? (string) $raw['ev'] : '',
            ], static fn ($v) => $v !== ''),
            default => [],
        };

        return $out === [] ? null : $out;
    }

    /** @return array<string, int|string> */
    private static function lcp(array $raw): array
    {
        $url = self::resource($raw['url'] ?? null);
        $tag = strtolower(self::text($raw['el'] ?? null, 32));
        $out = [
            'el' => match (true) {
                $url === '' => 'text',
                in_array($tag, ['img', 'image', 'video'], true) => $tag,
                default => 'background',
            },
        ];

        if ($url !== '') {
            $out['url'] = $url;
        }

        foreach (['bytes' => 1e9, 'w' => 20000, 'h' => 20000, 'nw' => 50000] as $key => $max) {
            $value = $raw[$key] ?? null;

            if ((is_int($value) || is_float($value)) && is_finite((float) $value) && $value > 0) {
                $out[$key] = (int) min($max, round((float) $value));
            }
        }

        return $out;
    }

    /** A resource URL without query and fragment (signed URLs carry tokens); `data:` URIs collapse. */
    public static function resource(mixed $url): string
    {
        $url = self::text($url, 1024);

        if ($url === '') {
            return '';
        }

        if (stripos($url, 'data:') === 0) {
            return 'data:';
        }

        $url = (string) preg_replace('/[?#].*$/s', '', $url);

        return preg_match('#^(https?:)?//|^/#i', $url) === 1 ? mb_substr($url, 0, 200, 'UTF-8') : '';
    }

    private static function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max, 'UTF-8') : '';
    }
}
