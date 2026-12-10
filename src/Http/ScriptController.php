<?php

namespace Elcreator\aAnalytics\Http;

use Elcreator\aAnalytics\Capture\Beacon;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /assets/e.js` (the path is `script_path`): the beacon, served by the CMS when no file
 * sits at that path. A bare route like the collector. Caching is explicit because the front
 * controller sends `Cache-Control: private`: a year when the URL carries the current `?v=`, an
 * hour otherwise, with an ETag either way.
 */
final class ScriptController
{
    public const ROUTE = 'aAnalytics.script';

    public static function register(Router $router): void
    {
        $router->get(Config::scriptPath(), [self::class, 'handle'])->name(self::ROUTE);
        $router->getRoutes()->refreshNameLookups();
    }

    public function handle(Request $request): Response
    {
        $version = Beacon::version();
        $etag = '"' . $version . '"';
        $maxAge = $request->query('v') === $version ? 31536000 : 3600;
        $headers = [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=' . $maxAge,
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ];

        $match = array_map('trim', explode(',', (string) $request->headers->get('If-None-Match', '')));

        if (in_array($etag, $match, true)) {
            return new Response('', 304, $headers);
        }

        return new Response((string) @file_get_contents(Beacon::file()), 200, $headers);
    }
}
