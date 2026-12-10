<?php

namespace Elcreator\aAnalytics\Api;

use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Collect\Collector;
use Elcreator\aAnalytics\Security\Guard;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The sApi endpoints ({@see AnalyticsRoutes}, {@see SecurityRoutes}). Plain class with no sApi
 * type, so it is tested without sApi. sApi has already checked the JWT and its scope; answers
 * follow sApi's conventions: `{"data": ...}`, errors as `application/problem+json`.
 */
final class Controller
{
    /** Headers a headless front-end's server sets for the visitor it forwards a beacon for. */
    public const CLIENT_IP = 'X-AA-Client-IP';

    public const CLIENT_UA = 'X-AA-Client-UA';

    public const CLIENT_LANG = 'X-AA-Client-Lang';

    public const CLIENT_HOST = 'X-AA-Host';

    /** `GET analytics/v1/stats`: the overview (KPIs, series, top lists). */
    public function stats(Request $request): JsonResponse
    {
        return self::answer(static fn () => Operations::overview($request->query->all()));
    }

    /** `GET analytics/v1/vitals`: `metric`, `device`, `group` as on the Vitals tab. */
    public function vitals(Request $request): JsonResponse
    {
        return self::answer(static fn () => Operations::vitals($request->query->all()));
    }

    /** `GET security/v1/actors`: mode, counts, top actors (`filter`, `limit`), newest evidence; with `target`, one actor. */
    public function actors(Request $request): JsonResponse
    {
        $args = $request->query->all();

        return self::answer(static fn () => Operations::text($args, 'target') !== '' ? Operations::actor($args) : Operations::threats($args));
    }

    /**
     * `POST analytics/v1/ingest`: a beacon body in the collector's wire format, sent by the
     * server of a front-end that renders outside Evo. The caller is a server with a JWT, so the
     * visitor comes from the X-AA-Client-* headers (else the visitor has no IP: counted without
     * a visitor hash); the caller's own IP and User-Agent never stand in for the visitor, which
     * would make every visitor one library bot. No origin check and no per-IP rate limit (the
     * JWT is the gate); the visitor's block still applies. Nothing is written before the
     * response: items go to the buffer like a beacon's.
     */
    public function ingest(Request $request): JsonResponse
    {
        try {
            $maxBytes = Config::collectorMaxBytes();
            $body = (string) $request->getContent();

            if (strlen($body) > $maxBytes) {
                return self::problem(413, Lang::get('api_too_large'));
            }

            $payload = BeaconPayload::parse($body, $maxBytes, Config::collectorMaxItems());

            if ($payload === null) {
                return self::problem(400, Lang::get('api_invalid_beacon'));
            }

            $ip = self::clientIp($request);

            if (Guard::blocked($ip) !== null) {
                return self::problem(403, Lang::get('api_blocked'));
            }

            return new JsonResponse(['data' => ['accepted' => Collector::accept(self::visitorRequest($request), $payload, $ip, true)]], 202);
        } catch (\Throwable) {
            return self::problem(500, Lang::get('api_failed'));
        }
    }

    public static function clientIp(Request $request): ?string
    {
        $ip = trim((string) $request->headers->get(self::CLIENT_IP, ''));

        return $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    /**
     * The request as the visitor made it: their User-Agent, language and the page's host. The
     * relaying server's own edge headers are dropped; the country then comes from GeoIP.
     */
    public static function visitorRequest(Request $request): Request
    {
        $visitor = $request->duplicate();
        $visitor->headers->remove('CF-IPCountry');
        $visitor->headers->set('User-Agent', mb_substr((string) $request->headers->get(self::CLIENT_UA, ''), 0, 512));
        $visitor->headers->set('Accept-Language', mb_substr((string) $request->headers->get(self::CLIENT_LANG, ''), 0, 128));
        $host = strtolower(trim((string) $request->headers->get(self::CLIENT_HOST, '')));

        if ($host !== '' && preg_match('/^[a-z0-9.-]{1,253}(?::\d{1,5})?$/', $host)) {
            $visitor->headers->set('Host', $host);
        }

        return $visitor;
    }

    /** @param \Closure(): array $build */
    private static function answer(\Closure $build): JsonResponse
    {
        try {
            return new JsonResponse(['data' => $build()]);
        } catch (ApiException $e) {
            return self::problem($e->status, $e->getMessage(), $e->errors);
        } catch (\Throwable) {
            return self::problem(500, Lang::get('api_failed'));
        }
    }

    /** RFC 9457 problem details, as sApi answers its own errors. @param array<string, string> $errors */
    public static function problem(int $status, string $detail, array $errors = []): JsonResponse
    {
        $body = ['type' => 'about:blank', 'title' => JsonResponse::$statusTexts[$status] ?? 'Error', 'status' => $status, 'detail' => $detail];

        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        return new JsonResponse($body, $status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store']);
    }
}
