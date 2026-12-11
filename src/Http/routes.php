<?php

use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

/*
 * The manager module's routes, relative to the module group (`mgr` middleware already applied).
 * A placeholder until the manager module card replaces it with the dashboard.
 */
Route::get('/', static function () {
    if (!evo()->hasPermission(Permissions::VIEW)) {
        return new JsonResponse(['ok' => false, 'error' => 'forbidden'], 403);
    }

    return new JsonResponse(['ok' => true, 'message' => Lang::get('module_placeholder')]);
});
