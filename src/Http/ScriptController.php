<?php

namespace Elcreator\aAnalytics\Http;

use Elcreator\aAnalytics\Capture\Beacon;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /assets/e.js` (the path is `script_path`): the beacon, and `GET /assets/v.js`
 * (`vitals.script_path`): the vitals module e.js loads; served by the CMS when no file sits at
 * the path, in the compact form of {@see Beacon::source()}. A bare route like the collector. Caching is explicit because the front
 * controller sends `Cache-Control: private`: a year when the URL carries the current `?v=`, an
 * hour otherwise, with an ETag either way.
 */
final class ScriptController
{
    public const ROUTE = 'aAnalytics.script';

    public const VITALS_ROUTE = 'aAnalytics.vitals';

    public static function register(Router $router): void
    {
        $router->get(Config::scriptPath(), [self::class, 'handle'])->name(self::ROUTE);

        if (Config::vitalsEnabled() && Config::vitalsScriptPath() !== Config::scriptPath()) {
            $router->get(Config::vitalsScriptPath(), [self::class, 'vitals'])->name(self::VITALS_ROUTE);
        }

        $router->getRoutes()->refreshNameLookups();
    }

    public function handle(Request $request): Response
    {
        return self::serve($request, Beacon::file());
    }

    public function vitals(Request $request): Response
    {
        return self::serve($request, Beacon::vitalsFile());
    }

    private static function serve(Request $request, string $file): Response
    {
        $version = Beacon::version($file);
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

        return new Response(Beacon::source($file), 200, $headers);
    }
}
