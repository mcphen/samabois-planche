<?php

use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DesktopController;
use App\Http\Middleware\LogUserActivity;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Routes de synchronisation (à protéger par un token dans le .env en production)
Route::prefix('sync')->group(function () {
    Route::post('/{tableName}', [SyncController::class, 'push']);
    Route::get('/{tableName}', [SyncController::class, 'pull']);
});

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// ── API v1 : applications desktop ─────────────────────────────────────────────
Route::prefix('v1')->withoutMiddleware(ThrottleRequests::class . ':api')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    // Test de connexion, sans authentification
    Route::get('/sync/status', fn () => response()->json(['status' => 'ok']))
        ->withoutMiddleware(LogUserActivity::class);

    Route::middleware(['auth:sanctum', 'throttle:desktop'])->withoutMiddleware(LogUserActivity::class)->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/sync/pull', [DesktopController::class, 'pull']);
        Route::get('/sync/ids', [DesktopController::class, 'ids']);
        // Journalisé par RequestDispatcher, avec la route réellement appelée
        Route::post('/request', [DesktopController::class, 'request']);
    });
});
