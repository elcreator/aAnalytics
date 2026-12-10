<?php

namespace Elcreator\aAnalytics\Reports;

use Elcreator\aAnalytics\Classify\Bots;
use Elcreator\aAnalytics\Contract\Edge;
use Elcreator\aAnalytics\Support\Manager;

/**
 * The Bots tab: bot traffic by class and by bot, AI crawlers, the most scraped pages, and (with
 * aCloudflare) edge pageviews against measured human pageviews, an estimate of the bot share
 * that never reaches PHP. Everything but the edge block comes from the rollups.
 */
final class BotTraffic
{
    /** aCloudflare's module name: its page holds the "Block AI bots" switch. */
    public const CLOUDFLARE_MODULE = 'aCloudflare';

    /**
     * @return array{hits: int, humans: int, classes: list<array>, bots: list<array>, ai: list<array>, pages: list<array>, edge: ?array, cloudflare: ?string}
     */
    public static function build(Query $query, Period $period, ?string $host = null): array
    {
        $classes = $query->bots($period->from, $period->to, ['bot_kind'], count(Bots::CLASSES));
        $humans = $query->totals($period->from, $period->to)['views'];

        return [
            'hits' => array_sum(array_column($classes, 'hits')),
            'humans' => $humans,
            'classes' => $classes,
            'bots' => $query->bots($period->from, $period->to, [], 50),
            'ai' => $query->bots($period->from, $period->to, ['bot_name', 'bot_check'], 50, Bots::AI),
            'pages' => $query->botPages($period->from, $period->to, 20),
            'edge' => self::edge($period, $host, $humans),
            'cloudflare' => Edge::get() !== null ? Manager::siblingModuleUrl(self::CLOUDFLARE_MODULE) : null,
        ];
    }

    /**
     * aCloudflare's `edgeStats()` for the period, reduced to what the page shows; null without
     * aCloudflare or when it does not know (no zone, no cached answer).
     *
     * @return array{requests: int, page_views: int, humans: int, bot_share: ?float}|null
     */
    public static function edge(Period $period, ?string $host, int $humans): ?array
    {
        try {
            $zone = new \DateTimeZone(date_default_timezone_get());
            $from = new \DateTimeImmutable($period->from . ' 00:00:00', $zone);
            $to = (new \DateTimeImmutable($period->to . ' 00:00:00', $zone))->modify('+1 day');
        } catch (\Throwable) {
            return null;
        }

        $stats = Edge::call('edgeStats', [$from, $to, $host]);

        if (!is_array($stats) || !is_numeric($stats['page_views'] ?? null)) {
            return null;
        }

        $pageViews = max(0, (int) $stats['page_views']);

        return [
            'requests' => is_numeric($stats['requests'] ?? null) ? (int) $stats['requests'] : 0,
            'page_views' => $pageViews,
            'humans' => $humans,
            'bot_share' => $pageViews > 0 ? round(100 * max(0, $pageViews - $humans) / $pageViews, 1) : null,
        ];
    }
}
