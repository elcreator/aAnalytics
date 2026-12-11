<?php

namespace Seiger\sApi\Contracts;

use Illuminate\Routing\Router;

/** Test stand-in for sApi's route provider contract. */
interface RouteProviderInterface
{
    public function register(Router $router): void;
}
