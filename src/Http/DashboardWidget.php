<?php

namespace Elcreator\aAnalytics\Http;

use Elcreator\aAnalytics\Reports\Chart;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Security\Digest;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Manager;
use Elcreator\aAnalytics\Support\Permissions;

/**
 * The manager home widget (`OnManagerWelcomeHome`). The core unserializes every listener's
 * answer and replaces its own set with the merge, so the answer is the widgets it handed in plus
 * ours (`serialize($p['widgets'] + $ours)`), or nothing at all: null is skipped, while any other
 * string would break the home page. The body goes through `parseText()`, so every value is
 * escaped with {@see Manager::escape()} and the markup holds no brackets, braces or script.
 */
final class DashboardWidget
{
    public const ID = 'aanalytics';

    public static function handle($params = []): ?string
    {
        try {
            if (!evo()->hasPermission(Permissions::VIEW)) {
                return null;
            }

            $widgets = is_array($params) && is_array($params['widgets'] ?? null) ? $params['widgets'] : [];

            return serialize($widgets + [self::ID => self::widget()]);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, string> one widget in the core's format */
    public static function widget(?\DateTimeInterface $now = null): array
    {
        return [
            'menuindex' => '15',
            'id' => self::ID,
            'cols' => 'col-sm-12 col-lg-6',
            'icon' => Manager::icon('chart-line', 'line-chart'),
            'title' => Manager::escape(Lang::get('widget_title')),
            'body' => self::body($now),
            'hide' => '0',
        ];
    }

    public static function body(?\DateTimeInterface $now = null): string
    {
        $week = Period::make('7d', null, null, $now);
        $query = new Query();
        $today = $query->totals($week->to, $week->to);
        $series = [];
        $byDay = array_column($query->series($week->from, $week->to), 'views', 'day');

        foreach ($week->each() as $day) {
            $series[] = $byDay[$day] ?? 0;
        }

        $live = $query->live(30, $now, 1);
        $pages = $query->pages($week->from, $week->to, 3);
        $e = [Manager::class, 'escape'];

        $html = '<div class="aa-widget" style="padding:.75rem 1rem">'
            . '<div style="display:flex;gap:1.5rem;align-items:flex-end;flex-wrap:wrap">'
            . self::stat(Lang::get('widget_visitors_today'), $today['visitors'])
            . self::stat(Lang::get('widget_views_today'), $today['views'])
            . self::stat(Lang::get('widget_live'), $live['views'])
            . '<div style="margin-left:auto;opacity:.8" title="' . $e(Lang::get('widget_week')) . '">' . Chart::sparkline($series) . '</div>'
            . '</div>';

        if ($pages !== []) {
            $html .= '<table class="table table-sm" style="margin:.75rem 0 0;width:100%"><tbody>';

            foreach ($pages as $page) {
                $html .= '<tr><td style="word-break:break-all">' . $e($page['path'] !== '' ? $page['path'] : '#' . $page['doc_id']) . '</td>'
                    . '<td style="text-align:right">' . $e(number_format($page['views'])) . '</td></tr>';
            }

            $html .= '</tbody></table>';
        } else {
            $html .= '<p style="margin:.75rem 0 0;opacity:.7">' . $e(Lang::get('widget_empty')) . '</p>';
        }

        $html .= self::securityAlert($now);

        return $html . '<p style="margin:.75rem 0 0"><a href="' . $e(Manager::moduleUrl()) . '" target="main">' . $e(Lang::get('widget_open')) . '</a></p></div>';
    }

    /**
     * The notify responder's line: blocked, challenged and suggested actors, when there are any.
     * Only for `aanalytics_security`: security data stays out of sight of plain viewers.
     */
    public static function securityAlert(?\DateTimeInterface $now = null): string
    {
        try {
            if (!evo()->hasPermission(Permissions::SECURITY) || !Config::securityResponder('notify')) {
                return '';
            }

            $counts = Digest::counts($now);

            if (array_sum($counts) === 0) {
                return '';
            }

            return '<p class="aa-security-alert" style="margin:.75rem 0 0;padding:.35rem .5rem;border-left:3px solid #b45309">'
                . Manager::escape(Lang::get('widget_security', $counts)) . '</p>';
        } catch (\Throwable) {
            return '';
        }
    }

    private static function stat(string $label, int $value): string
    {
        return '<div><div style="font-size:1.5rem;font-weight:600;line-height:1.2">' . Manager::escape(number_format($value)) . '</div>'
            . '<div style="font-size:.8rem;opacity:.7">' . Manager::escape($label) . '</div></div>';
    }
}
