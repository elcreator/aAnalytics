<?php

use Elcreator\aAnalytics\Http\ManagerController;
use Illuminate\Support\Facades\Route;

/*
 * The manager module's routes, relative to the module group (`mgr` middleware already applied).
 * Every state change is a POST carrying the CSRF token; the controller checks permissions.
 */
Route::get('/', [ManagerController::class, 'index']);
Route::get('/overview.json', [ManagerController::class, 'overview']);
Route::get('/content.json', [ManagerController::class, 'content']);
Route::get('/goals.json', [ManagerController::class, 'goals']);
Route::get('/vitals.json', [ManagerController::class, 'vitals']);
Route::get('/bots.json', [ManagerController::class, 'bots']);
Route::get('/security.json', [ManagerController::class, 'security']);
Route::get('/security.csv', [ManagerController::class, 'securityExport']);
Route::get('/export', [ManagerController::class, 'export']);
Route::get('/doctor', [ManagerController::class, 'doctor']);
Route::post('/annotations', [ManagerController::class, 'storeAnnotation']);
Route::post('/annotations/{id}/delete', [ManagerController::class, 'deleteAnnotation'])->where('id', '[0-9]+');
Route::post('/goals', [ManagerController::class, 'storeGoal']);
Route::post('/goals/{id}/delete', [ManagerController::class, 'deleteGoal'])->where('id', '[0-9]+');
Route::post('/partitions', [ManagerController::class, 'partition']);
Route::post('/security/action', [ManagerController::class, 'securityAction']);
