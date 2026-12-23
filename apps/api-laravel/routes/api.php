<?php

use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DomainController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\ProviderController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

/*
 * Same paths and JSON as apps/api (the Fastify API). Ported so far: health, auth, users, API tokens, system,
 * mail servers (providers, without the inventory sync, the deployment check and the sending IP routes),
 * domains with their DNS health check (without the automatic setup and the DNS automation routes).
 * Every other /api route answers 404 { error: "not_found" } until its module is ported
 * (docs/MIGRATION_PLAN_LARAVEL_NUXT_MYSQL.md, section 5).
 */

Route::get('/health/live', [HealthController::class, 'live']);
Route::get('/health/ready', [HealthController::class, 'ready']);

Route::post('/api/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/api/auth/logout', [AuthController::class, 'logout']);
Route::get('/api/auth/me', [AuthController::class, 'me']);

Route::middleware('role:viewer')->group(function () {
    Route::get('/api/system', [SystemController::class, 'show']);

    Route::get('/api/provider-kinds', [ProviderController::class, 'kinds']);
    Route::get('/api/providers', [ProviderController::class, 'index']);
    Route::get('/api/providers/{id}', [ProviderController::class, 'show']);

    Route::get('/api/domains', [DomainController::class, 'index']);
    Route::get('/api/domains/{id}', [DomainController::class, 'show']);
    Route::get('/api/domains/{id}/health', [DomainController::class, 'health']);
});

Route::middleware('role:operator')->group(function () {
    Route::post('/api/providers/{id}/health', [ProviderController::class, 'health']);

    Route::post('/api/domains', [DomainController::class, 'store']);
    Route::post('/api/domains/import', [DomainController::class, 'import']);
    Route::post('/api/domains/dns-check', [DomainController::class, 'dnsCheckMany']);
    Route::post('/api/domains/{id}/dns-check', [DomainController::class, 'dnsCheck']);
    Route::patch('/api/domains/{id}', [DomainController::class, 'update']);
});

Route::middleware('role:admin')->group(function () {
    Route::get('/api/users', [UserController::class, 'index']);
    Route::post('/api/users', [UserController::class, 'store']);
    Route::patch('/api/users/{id}', [UserController::class, 'update']);

    Route::get('/api/api-tokens', [ApiTokenController::class, 'index']);
    Route::post('/api/api-tokens', [ApiTokenController::class, 'store']);
    Route::delete('/api/api-tokens/{id}', [ApiTokenController::class, 'destroy']);

    Route::delete('/api/domains/{id}', [DomainController::class, 'destroy']);
});

// Mail servers are platform-owner only.
Route::middleware('role:owner')->group(function () {
    Route::post('/api/providers', [ProviderController::class, 'store']);
    Route::patch('/api/providers/{id}', [ProviderController::class, 'update']);
    Route::delete('/api/providers/{id}', [ProviderController::class, 'destroy']);
    Route::put('/api/providers/{id}/secret', [ProviderController::class, 'secret']);
});

// One file per ported module (routes/modules/*.php), so modules can be added without touching this file.
foreach (glob(__DIR__.'/modules/*.php') ?: [] as $moduleRoutes) {
    require $moduleRoutes;
}
