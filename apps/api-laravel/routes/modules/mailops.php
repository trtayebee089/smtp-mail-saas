<?php

use App\Http\Controllers\ReputationController;
use App\Http\Controllers\SendingIpController;
use App\Http\Middleware\FullModeOnly;
use Illuminate\Support\Facades\Route;

/*
 * Mail operations: sending IPs (a fixed pool per domain), the mail server deployment check, and reputation
 * (blocklists and reverse DNS). Same paths and JSON as apps/api/src/routes/index.ts and routes/scale.ts.
 */

// Sending IPs and the domain → IP pool are platform-owner only (rules: App\Services\SendingIps).
Route::middleware('role:owner')->group(function () {
    Route::get('/api/providers/{id}/sending-ips', [SendingIpController::class, 'index']);
    Route::post('/api/providers/{id}/sending-ips', [SendingIpController::class, 'store']);
    Route::patch('/api/providers/{id}/sending-pool', [SendingIpController::class, 'poolSize']);
    Route::post('/api/providers/{id}/server-check', [SendingIpController::class, 'serverCheck']);
    Route::patch('/api/sending-ips/{id}', [SendingIpController::class, 'update']);
    Route::post('/api/sending-ips/{id}/pause', [SendingIpController::class, 'pause']);
    Route::post('/api/sending-ips/{id}/resume', [SendingIpController::class, 'resume']);
    Route::post('/api/domains/{id}/sending-ip', [SendingIpController::class, 'moveDomain']);
});

// Reputation routes exist in full mode only; in Mailbox mode they answer 404 like an unknown route.
Route::middleware([FullModeOnly::class, 'role:viewer'])->get('/api/reputation', [ReputationController::class, 'index']);
Route::middleware([FullModeOnly::class, 'role:operator'])->post('/api/reputation/check', [ReputationController::class, 'check']);
Route::middleware([FullModeOnly::class, 'role:owner'])->post('/api/sending-ips', [ReputationController::class, 'storeIp']);
