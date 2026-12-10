<?php

namespace Elcreator\aAnalytics\Capture;

use Carbon\Carbon;
use Elcreator\aAnalytics\Collect\Buffer;
use Elcreator\aAnalytics\Contract\Edge;
use Elcreator\aAnalytics\Collect\Collector;
use Elcreator\aAnalytics\Collect\Enricher;
use Elcreator\aAnalytics\Collect\Record;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Elcreator\aAnalytics\Support\Privacy;
use Elcreator\aAnalytics\Support\SiteKey;
use Illuminate\Http\Request;

/**
 * Server-side hits: what a beacon cannot see (no-JS clients, bots, 404s).
 *
 * Both events only take note and schedule one end-of-request callback; the row is built there,
 * after the response, once the final status is known. That keeps the request cost to a sampling
 * draw, and settles the cases where a document resolved at `OnWebPageInit` ends as a 404 or a
 * redirect: one row with the real status. `OnPageNotFound` is a router for several packages
 * (sSeo redirects, sCommerce product URLs, aMount files), so a 404 is recorded only when the
 * response really is a 404.
 */
final class ServerCapture
{
    public const SOURCE = 'server';

    /** An edge-cached site: kept for the security layer, never counted as a pageview. */
    public const SOURCE_SECURITY = 'security';

    /** @var \Closure(): (int|false)|null test seam for `http_response_code()` */
    public static ?\Closure $status = null;

    /** @var \Closure(): float|null test seam for the sampling draw, 0 <= x < 1 */
    public static ?\Closure $random = null;

    private static ?Request $request = null;

    private static ?int $docId = null;

    private static bool $notFound = false;

    private static bool $scheduled = false;

    /** `OnWebPageInit`: the document is resolved (cached page or not). */
    public static function pageInit(?Request $request, int $docId): void
    {
        if (!Config::serverHitsEnabled() || $request === null || !self::sampled()) {
            return;
        }

        self::$request = $request;
        self::$docId = $docId;
        self::schedule();
    }

    /** `OnPageNotFound`: maybe a 404, unless a router on the same event answers. */
    public static function pageNotFound(?Request $request): void
    {
        if (!Config::notFoundEnabled() || $request === null) {
            return;
        }

        self::$request ??= $request;
        self::$notFound = true;
        self::schedule();
    }

    /**
     * End of the request: at most one record, with the final status. A 404 seen through
     * `OnPageNotFound` is never sampled; a router's 200 or 301 there records nothing unless a
     * document hit was noted too.
     */
    public static function finish(): int
    {
        $request = self::$request;
        $docId = self::$docId;
        $notFound = self::$notFound;
        self::reset();

        if ($request === null) {
            return 0;
        }

        $status = self::responseStatus();
        $realNotFound = $notFound && $status === 404;

        if ($docId === null && !$realNotFound) {
            return 0;
        }

        try {
            $record = self::record($request, $realNotFound ? 0 : (int) $docId, $status, !$realNotFound && self::edgeCached());
        } catch (\Throwable) {
            return 0;
        }

        if ($record === null) {
            return 0;
        }

        Buffer::add($record);
        // Already past the response: write now rather than rely on a second shutdown pass.
        Buffer::flush();

        return 1;
    }

    public static function reset(): void
    {
        self::$request = null;
        self::$docId = null;
        self::$notFound = false;
        self::$scheduled = false;
    }

    private static function record(Request $request, int $docId, int $status, bool $securityOnly): ?Record
    {
        $privacy = Privacy::fromRequest($request);

        if (!Privacy::allowsCounting($privacy)) {
            return null;
        }

        $ip = Ip::client($request);
        $hashable = Privacy::allowsVisitorHash($privacy) && $ip !== null;
        $siteKey = SiteKey::current();
        $ts = Carbon::now()->format('Y-m-d H:i:s');
        $context = Enricher::context($request, $ip);

        $row = ['ts' => $ts, 'site_key' => $siteKey, 'beacon' => null, 'source' => $securityOnly ? self::SOURCE_SECURITY : self::SOURCE, 'doc_id' => $docId, 'status' => $status]
            + Collector::pageColumns($request->getRequestUri(), (string) $request->headers->get('Referer', ''), strtolower($request->getHost()))
            + Collector::contextColumns($context, Collector::headerLang($request));

        return new Record(
            kind: Record::SERVER,
            beacon: '',
            siteKey: $siteKey,
            ts: $ts,
            row: $row,
            ip: $hashable ? $ip : null,
            userAgent: $hashable ? (string) $request->headers->get('User-Agent', '') : null,
            security: $ip !== null && Config::securitySensors() ? self::security($request, $ip) : null,
        );
    }

    /**
     * The request facts the inline sensors read ({@see \Elcreator\aAnalytics\Security\Sensors}):
     * kept on the record in memory only and dropped with the IP before any write.
     *
     * @return array<string, mixed>
     */
    private static function security(Request $request, string $ip): array
    {
        $uri = $request->getRequestUri();
        $query = strpos($uri, '?');

        return [
            'ip' => $ip,
            'ua' => (string) $request->headers->get('User-Agent', ''),
            'method' => strtoupper($request->getRealMethod()),
            'query' => $query !== false ? substr($uri, $query + 1, 2048) : '',
            'secure' => $request->isSecure(),
            'accept' => trim((string) $request->headers->get('Accept', '')) !== '',
            'accept_language' => trim((string) $request->headers->get('Accept-Language', '')) !== '',
            'client_hints' => trim((string) $request->headers->get('Sec-CH-UA', '')) !== '',
        ];
    }

    private static function sampled(): bool
    {
        $rate = Config::serverHitSample();

        if ($rate >= 1.0) {
            return true;
        }

        $draw = self::$random !== null ? (self::$random)() : mt_rand() / (mt_getrandmax() + 1);

        return $draw < $rate;
    }

    /** CLI has no response code; a document that got this far without one is a 200. */
    private static function responseStatus(): int
    {
        $code = self::$status !== null ? (self::$status)() : http_response_code();

        return is_int($code) && $code > 0 ? $code : 200;
    }

    /** aCloudflare's soft contract: is this HTML served from the edge cache for most visitors? */
    private static function edgeCached(): bool
    {
        return (bool) Edge::call('htmlEdgeCached');
    }

    private static function schedule(): void
    {
        if (self::$scheduled) {
            return;
        }

        self::$scheduled = true;

        try {
            $evo = function_exists('evo') ? evo() : null;

            if ($evo !== null && method_exists($evo, 'deferAfterResponse')) {
                $evo->deferAfterResponse(static fn () => self::finish());

                return;
            }
        } catch (\Throwable) {
            // No CMS instance: a plain shutdown function.
        }

        register_shutdown_function(static fn () => self::finish());
    }
}
