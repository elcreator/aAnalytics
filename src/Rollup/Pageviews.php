<?php

namespace Elcreator\aAnalytics\Rollup;

use Illuminate\Database\Query\Builder;

/**
 * What counts as a human pageview, shared by the rollups and the raw "live" report so the two
 * always agree: beacon rows only (`server` rows are no-JS and bot analysis, `security` rows are
 * edge-cached server hits), not flagged as a bot, and not the site's error page unless it is the start page (a real 404
 * already has its `status=404` server row; the beacon on the error page would count it twice).
 */
final class Pageviews
{
    public const SOURCE = 'beacon';

    public static function scope(Builder $query): Builder
    {
        $query->where('source', self::SOURCE)->where('is_bot', false);

        $error = self::errorPage();

        if ($error > 0) {
            $query->where('doc_id', '<>', $error);
        }

        return $query;
    }

    /**
     * The CMS `error_page` setting; 0 when unknown or when it is the start page (a stock
     * install seeds both as 1, and the home page must keep its views).
     */
    public static function errorPage(): int
    {
        try {
            if (!function_exists('evo') || !method_exists(evo(), 'getConfig')) {
                return 0;
            }

            $error = (int) evo()->getConfig('error_page', 0);

            return $error === (int) evo()->getConfig('site_start', 0) ? 0 : $error;
        } catch (\Throwable) {
            return 0;
        }
    }
}
