<?php

namespace Elcreator\aAnalytics\Reports;

use Elcreator\aAnalytics\Support\Manager;

/**
 * Plain inline SVG charts: no library, no script, colours from `currentColor` and CSS classes so
 * the page's theme (or evo-ui's) decides them. Every text goes through {@see Manager::escape()}.
 */
final class Chart
{
    private const W = 720;
    private const H = 200;
    private const PAD_L = 44;
    private const PAD_R = 8;
    private const PAD_T = 10;
    private const PAD_B = 24;

    /**
     * A daily line chart: the first series is drawn as an area, the others as lines.
     *
     * @param list<string> $days x axis, `Y-m-d`
     * @param array<string, list<int|float>> $series css class => one value per day
     * @param array<string, list<string>> $marks day => annotation texts (vertical markers)
     * @param array<string, string> $labels css class => legend text
     */
    public static function lines(array $days, array $series, array $marks = [], array $labels = [], string $title = ''): string
    {
        $n = count($days);
        $max = 0.0;

        foreach ($series as $values) {
            foreach ($values as $value) {
                $max = max($max, (float) $value);
            }
        }

        $top = self::niceMax($max);
        $plotW = self::W - self::PAD_L - self::PAD_R;
        $plotH = self::H - self::PAD_T - self::PAD_B;
        $x = static fn (int $i): float => self::PAD_L + ($n <= 1 ? $plotW / 2 : $plotW * $i / ($n - 1));
        $y = static fn (float $v): float => self::PAD_T + $plotH - ($top > 0 ? $plotH * $v / $top : 0);

        $out = '<svg class="aa-chart" viewBox="0 0 ' . self::W . ' ' . self::H . '" role="img" xmlns="http://www.w3.org/2000/svg">';
        $out .= $title !== '' ? '<title>' . Manager::escape($title) . '</title>' : '';

        foreach ([0, 0.5, 1] as $share) {
            $gy = self::f($y($top * $share));
            $out .= '<line class="aa-grid" x1="' . self::PAD_L . '" x2="' . (self::W - self::PAD_R) . '" y1="' . $gy . '" y2="' . $gy . '"/>';
            $out .= '<text class="aa-axis" x="' . (self::PAD_L - 6) . '" y="' . $gy . '" text-anchor="end" dominant-baseline="middle">' . self::number($top * $share) . '</text>';
        }

        if ($n > 0) {
            $out .= '<text class="aa-axis" x="' . self::PAD_L . '" y="' . (self::H - 6) . '">' . Manager::escape($days[0]) . '</text>';

            if ($n > 1) {
                $out .= '<text class="aa-axis" x="' . (self::W - self::PAD_R) . '" y="' . (self::H - 6) . '" text-anchor="end">' . Manager::escape($days[$n - 1]) . '</text>';
            }
        }

        foreach ($days as $i => $day) {
            if (empty($marks[$day])) {
                continue;
            }

            $mx = self::f($x($i));
            $out .= '<g class="aa-mark"><title>' . Manager::escape($day . ': ' . implode('; ', $marks[$day])) . '</title>'
                . '<line x1="' . $mx . '" x2="' . $mx . '" y1="' . self::PAD_T . '" y2="' . (self::PAD_T + $plotH) . '"/>'
                . '<circle cx="' . $mx . '" cy="' . self::PAD_T . '" r="4"/></g>';
        }

        $first = true;

        foreach ($series as $class => $values) {
            $points = [];

            foreach ($days as $i => $day) {
                $points[] = self::f($x($i)) . ',' . self::f($y((float) ($values[$i] ?? 0)));
            }

            if ($points === []) {
                continue;
            }

            $cls = Manager::escape((string) $class);

            if ($first) {
                $base = self::f($y(0));
                $out .= '<polygon class="aa-area ' . $cls . '" points="' . self::f($x(0)) . ',' . $base . ' ' . implode(' ', $points) . ' ' . self::f($x($n - 1)) . ',' . $base . '"/>';
            }

            $out .= $n === 1
                ? '<circle class="aa-dot ' . $cls . '" cx="' . explode(',', $points[0])[0] . '" cy="' . explode(',', $points[0])[1] . '" r="3"/>'
                : '<polyline class="aa-line ' . $cls . '" points="' . implode(' ', $points) . '"/>';
            $first = false;
        }

        $out .= '</svg>';

        if ($labels !== []) {
            $out .= '<div class="aa-legend">';

            foreach ($labels as $class => $label) {
                $out .= '<span class="aa-key ' . Manager::escape((string) $class) . '">' . Manager::escape($label) . '</span>';
            }

            $out .= '</div>';
        }

        return $out;
    }

    /** A tiny line without axes or text, for the dashboard widget. */
    public static function sparkline(array $values, int $width = 160, int $height = 32): string
    {
        $values = array_values(array_map('floatval', $values));
        $n = count($values);
        $max = $values === [] ? 0.0 : max($values);
        $points = [];

        foreach ($values as $i => $value) {
            $px = $n <= 1 ? $width / 2 : ($width - 2) * $i / ($n - 1) + 1;
            $py = $height - 2 - ($max > 0 ? ($height - 4) * $value / $max : 0);
            $points[] = self::f($px) . ',' . self::f($py);
        }

        return '<svg class="aa-spark" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">'
            . ($points === [] ? '' : '<polyline fill="none" stroke="currentColor" stroke-width="1.5" points="' . implode(' ', $points) . '"/>')
            . '</svg>';
    }

    /** 1, 2 or 5 times a power of ten at or above the value; 0 stays 0 (a flat line at the bottom). */
    public static function niceMax(float $max): float
    {
        if ($max <= 0) {
            return 0.0;
        }

        $power = 10 ** floor(log10($max));

        foreach ([1, 2, 5, 10] as $step) {
            if ($step * $power >= $max) {
                return $step * $power;
            }
        }

        return 10 * $power;
    }

    private static function number(float $value): string
    {
        if ($value >= 1_000_000) {
            return rtrim(rtrim(number_format($value / 1_000_000, 1, '.', ''), '0'), '.') . 'M';
        }

        if ($value >= 10_000) {
            return rtrim(rtrim(number_format($value / 1000, 1, '.', ''), '0'), '.') . 'k';
        }

        // Small fractional axes (CLS, a half step of 1) keep two decimals.
        if ($value < 100 && $value != floor($value)) {
            return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        }

        return (string) (int) round($value);
    }

    private static function f(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
