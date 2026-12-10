<?php

namespace Elcreator\aAnalytics\Api;

use Elcreator\aAnalytics\Support\Config;
use Illuminate\Routing\Router;
use Seiger\sApi\Contracts\RouteProviderInterface;

/**
 * sApi routes under `security/v1/` (endpoint `security`). Actors carry raw IPs, so the scope is
 * separate from the analytics read scope.
 */
final class SecurityRoutes implements RouteProviderInterface
{
    public function register(Router $router): void
    {
        $router->group(['prefix' => 'security/v1'], static function (Router $router): void {
            $router->get('actors', [Controller::class, 'actors'])->middleware('sapi.jwt:' . Config::apiScope('security'))->name('actors');
        });
    }
}
