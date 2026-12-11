<?php

use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

/*
 * Same paths and JSON as apps/api (the Fastify API). Ported so far: health, auth, users, API tokens, system.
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
});

Route::middleware('role:admin')->group(function () {
    Route::get('/api/users', [UserController::class, 'index']);
    Route::post('/api/users', [UserController::class, 'store']);
    Route::patch('/api/users/{id}', [UserController::class, 'update']);

    Route::get('/api/api-tokens', [ApiTokenController::class, 'index']);
    Route::post('/api/api-tokens', [ApiTokenController::class, 'store']);
    Route::delete('/api/api-tokens/{id}', [ApiTokenController::class, 'destroy']);
});
