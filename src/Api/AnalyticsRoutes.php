<?php

namespace Elcreator\aAnalytics\Api;

use Elcreator\aAnalytics\Support\Config;
use Illuminate\Routing\Router;
use Seiger\sApi\Contracts\RouteProviderInterface;

/**
 * sApi routes under `analytics/v1/` (composer `extra.sapi.route_providers`, endpoint `analytics`,
 * version empty so the path keeps the package's own `v1`). sApi wraps them in `sapi.jwt`; each
 * route adds its scope. sApi loads this class only when it is installed.
 */
final class AnalyticsRoutes implements RouteProviderInterface
{
    public function register(Router $router): void
    {
        $router->group(['prefix' => 'analytics/v1'], static function (Router $router): void {
            $router->get('stats', [Controller::class, 'stats'])->middleware('sapi.jwt:' . Config::apiScope('read'))->name('stats');
            $router->get('vitals', [Controller::class, 'vitals'])->middleware('sapi.jwt:' . Config::apiScope('read'))->name('vitals');
            $router->post('ingest', [Controller::class, 'ingest'])->middleware('sapi.jwt:' . Config::apiScope('ingest'))->name('ingest');
        });
    }
}
