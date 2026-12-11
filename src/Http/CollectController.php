<?php

namespace Elcreator\aAnalytics\Http;

use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Collect\Collector;
use Elcreator\aAnalytics\Collect\OriginGuard;
use Elcreator\aAnalytics\Collect\RateLimiter;
use Elcreator\aAnalytics\Security\Guard;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /_e` (the path is `collector_path`). Registered without the `web` middleware group, which
 * is where the CMS puts StartSession: no session, so no cookie. The checks run cheapest first
 * (size, origin, rate, schema) and nothing here touches the database: accepted items go to the
 * buffer, which is written after the response.
 */
final class CollectController
{
    public const ROUTE = 'aAnalytics.collect';

    /** A bare route: no middleware at all. */
    public static function register(Router $router): void
    {
        $router->post(Config::collectorPath(), [self::class, 'handle'])->name(self::ROUTE);
        // The name was set after the route joined the collection.
        $router->getRoutes()->refreshNameLookups();
    }

    public function handle(Request $request): Response
    {
        try {
            $maxBytes = Config::collectorMaxBytes();
            $declared = $request->headers->get('Content-Length');

            if ($declared !== null && (int) $declared > $maxBytes) {
                return self::respond(413);
            }

            $body = (string) $request->getContent();

            if (strlen($body) > $maxBytes) {
                return self::respond(413);
            }

            if (!OriginGuard::allows($request)) {
                return self::respond(403);
            }

            $ip = Ip::client($request);

            if (($blocked = Guard::blocked($ip)) !== null) {
                return self::respond(Config::securityBlockStatus(), Guard::headers($blocked['retry']));
            }

            if (!RateLimiter::attempt($ip ?? 'unknown', Config::collectorRateLimit())) {
                return self::respond(429);
            }

            $payload = BeaconPayload::parse($body, $maxBytes, Config::collectorMaxItems());

            if ($payload === null) {
                return self::respond(400);
            }

            Collector::accept($request, $payload, $ip);
        } catch (\Throwable) {
            // A beacon has no one to show an error to; the page must never notice.
        }

        return self::respond(204);
    }

    private static function respond(int $status, array $headers = []): Response
    {
        return new Response('', $status, $headers + ['Cache-Control' => 'no-store']);
    }
}
