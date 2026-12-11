<?php

namespace Elcreator\aAnalytics\Collect;

use Carbon\Carbon;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Privacy;
use Elcreator\aAnalytics\Support\SiteKey;
use Elcreator\aAnalytics\Support\WebVitals;
use Illuminate\Http\Request;

/**
 * Turns a validated beacon into buffered records: privacy decision, enrichment and row building.
 * Pure in-memory work; the database is only reached by the deferred flush.
 */
final class Collector
{
    /**
     * @param bool $forwarded relayed by a front-end's server (sApi ingest): no edge country
     * @return int records buffered (0 when privacy says drop)
     */
    public static function accept(Request $request, BeaconPayload $payload, ?string $ip, bool $forwarded = false): int
    {
        $privacy = Privacy::fromRequest($request, ['dnt' => $payload->dnt, 'gpc' => $payload->gpc]);

        if (!Privacy::allowsCounting($privacy)) {
            return 0;
        }

        $hashable = Privacy::allowsVisitorHash($privacy) && $ip !== null;
        $ua = (string) $request->headers->get('User-Agent', '');
        $hints = [];

        foreach ($payload->items as $item) {
            if (isset($item['hints'])) {
                $hints = $item['hints'];
                break;
            }
        }

        $context = Enricher::context($request, $ip, $hints + ['headless' => $payload->headless], $forwarded);
        $siteKey = SiteKey::current();
        $ts = Carbon::now()->format('Y-m-d H:i:s');
        $ownHost = strtolower($request->getHost());
        $lang = self::headerLang($request);
        $count = 0;

        foreach ($payload->items as $item) {
            // Bots keep their hits (for the Bots report) but never reach events, goals, funnels or vitals.
            if ($context['is_bot'] && in_array($item['kind'], [BeaconPayload::EVENT, BeaconPayload::VITAL], true)) {
                continue;
            }

            if ($item['kind'] === BeaconPayload::VITAL && !Config::vitalsEnabled()) {
                continue;
            }

            $row = match ($item['kind']) {
                BeaconPayload::PAGEVIEW => self::hit($item, $context, $ownHost, $lang),
                BeaconPayload::ENGAGEMENT => ['engaged_ms' => $item['engaged_ms'], 'scroll_pct' => $item['scroll_pct']],
                BeaconPayload::EVENT => self::event($item),
                BeaconPayload::VITAL => self::vital($item, $context),
            };

            $withVisitor = $hashable && in_array($item['kind'], [BeaconPayload::PAGEVIEW, BeaconPayload::EVENT], true);

            Buffer::add(new Record(
                kind: $item['kind'],
                beacon: $item['id'],
                siteKey: $siteKey,
                ts: $ts,
                row: $item['kind'] === BeaconPayload::ENGAGEMENT ? $row : ['ts' => $ts, 'site_key' => $siteKey] + $row,
                target: $item['pid'] ?? null,
                ip: $withVisitor ? $ip : null,
                userAgent: $withVisitor ? $ua : null,
            ));

            $count++;
        }

        return $count;
    }

    /** Every column of aa_hits except ts, site_key, visitor and session, cut to the column sizes. */
    private static function hit(array $item, array $context, string $ownHost, string $lang): array
    {
        return ['beacon' => $item['id'], 'source' => 'beacon', 'doc_id' => $item['doc_id'], 'status' => 200]
            + self::pageColumns($item['url'], $item['referrer'], $ownHost)
            + self::contextColumns($context, $item['lang'] !== '' ? $item['lang'] : $lang, $item['screen']);
    }

    /**
     * Path, redacted query, referrer, channel and UTM columns of a hit; shared with server hits.
     *
     * @return array<string, string>
     */
    public static function pageColumns(string $url, string $referrer, string $ownHost): array
    {
        $page = Enricher::page($url);
        $ref = Enricher::referrer($referrer);
        $utm = [];

        foreach (['source', 'medium', 'campaign', 'term', 'content'] as $name) {
            $utm['utm_' . $name] = BeaconPayload::string($page['params']['utm_' . $name] ?? '', 191);
        }

        return [
            'path' => BeaconPayload::string($page['path'], 1024),
            'query_redacted' => BeaconPayload::string($page['query'], 1024),
            'ref_host' => BeaconPayload::string($ref['host'], 191),
            'ref_path' => BeaconPayload::string($ref['path'], 512),
            'channel' => Enricher::channel($ref['host'], $ownHost, $page['params']),
        ] + $utm;
    }

    /** Device, browser, bot and language columns of a hit, from {@see Enricher::context()}. */
    public static function contextColumns(array $context, string $lang, string $screen = ''): array
    {
        return [
            'device' => $context['device'],
            'browser' => $context['browser'],
            'os' => $context['os'],
            'country' => $context['country'],
            'lang' => $lang,
            'screen_class' => $screen,
            'is_bot' => $context['is_bot'],
            'bot_kind' => $context['bot_kind'],
            'bot_name' => BeaconPayload::string($context['bot_name'] ?? '', 64),
            'bot_check' => '',
            'engaged_ms' => 0,
            'scroll_pct' => 0,
        ];
    }

    private static function event(array $item): array
    {
        $props = self::eventProps($item['name'], $item['props']);

        return [
            'doc_id' => $item['doc_id'],
            'name' => $item['name'],
            'props' => $props !== null ? json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'value' => $item['value'],
        ];
    }

    /**
     * The automatic events keep only what e.js is meant to send, whatever a client posts: a
     * link URL without query or fragment (`download`, `outbound`), nothing for `mailto`/`tel`.
     *
     * @param array<string, scalar|null>|null $props
     * @return array<string, scalar|null>|null
     */
    public static function eventProps(string $name, ?array $props): ?array
    {
        if (in_array($name, ['mailto', 'tel'], true)) {
            return null;
        }

        if (in_array($name, ['download', 'outbound'], true) && is_array($props)) {
            $url = is_string($props['url'] ?? null) ? (string) preg_replace('/[?#].*$/s', '', $props['url']) : '';
            $props = array_filter(['url' => $url, 'ext' => is_string($props['ext'] ?? null) ? strtolower(substr($props['ext'], 0, 10)) : null], static fn ($v) => $v !== null && $v !== '');

            return $props !== [] ? $props : null;
        }

        return $props;
    }

    /** The rating comes from the thresholds, not the client; attribution keeps only the known keys. */
    private static function vital(array $item, array $context): array
    {
        $attribution = WebVitals::attribution($item['metric'], $item['attribution']);

        return [
            'doc_id' => $item['doc_id'],
            'path' => BeaconPayload::string(Enricher::page($item['url'])['path'], 1024),
            'metric' => $item['metric'],
            'value' => $item['value'],
            'rating' => WebVitals::rating($item['metric'], $item['value']),
            'device' => $context['device'],
            'attribution' => $attribution !== null ? json_encode($attribution, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ];
    }

    /** The first language of Accept-Language, when the beacon sent none. */
    public static function headerLang(Request $request): string
    {
        $first = trim(explode(',', (string) $request->headers->get('Accept-Language', ''))[0]);
        $first = trim(explode(';', $first)[0]);

        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', $first) === 1 ? $first : '';
    }
}
