<?php

namespace Elcreator\aAnalytics\Collect;

use Elcreator\aAnalytics\Support\Config;
use Illuminate\Http\Request;

/**
 * Beacons from other sites are refused. The sending page is the `Origin` header (browsers send
 * it on every POST), else the `Referer`. Allowed: the request's own host, the host of `site_url`
 * and `collector.hosts`. Neither header present is refused unless `collector.require_origin` is
 * off; `Origin: null` (sandboxed frames, file://) is always refused.
 */
final class OriginGuard
{
    public static function allows(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        if ($origin === null || trim($origin) === '') {
            $origin = $request->headers->get('Referer');
        }

        if ($origin === null || trim($origin) === '') {
            return !Config::collectorRequiresOrigin();
        }

        $host = strtolower((string) parse_url(trim($origin), PHP_URL_HOST));

        return $host !== '' && in_array($host, self::hosts($request), true);
    }

    /** @return list<string> */
    public static function hosts(Request $request): array
    {
        $hosts = Config::collectorHosts();
        $hosts[] = strtolower($request->getHost());

        try {
            $site = (string) evo()->getConfig('site_url', '');
            $siteHost = $site !== '' ? strtolower((string) parse_url($site, PHP_URL_HOST)) : '';

            if ($siteHost !== '') {
                $hosts[] = $siteHost;
            }
        } catch (\Throwable) {
            // No CMS config: the request host and the configured list remain.
        }

        return array_values(array_unique(array_filter($hosts, static fn (string $h) => $h !== '')));
    }
}
