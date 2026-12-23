<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GoLiveController;
use App\Http\Controllers\ToolController;
use App\Http\Middleware\InsightsFullMode;
use App\Http\Middleware\PasswordExportLimit;
use Illuminate\Support\Facades\Route;

/*
 * Insights: dashboard numbers, capacity, activity log, sending tools (accounts, API push, CSV files), and, in
 * full mode only, the go-live checklist and warm-up ramp. Ports of the matching routes in
 * apps/api/src/routes/index.ts, connect.ts and golive.ts.
 */
$toolCsv = 'instantly\.csv|smartlead\.csv';

Route::middleware('role:viewer')->group(function () use ($toolCsv) {
    Route::get('/api/dashboard', [DashboardController::class, 'dashboard']);
    Route::get('/api/capacity', [DashboardController::class, 'capacity']);
    Route::get('/api/audit-logs', [DashboardController::class, 'auditLogs']);

    Route::get('/api/tool-accounts', [ToolController::class, 'index']);
    Route::get('/api/tool-push', [ToolController::class, 'runs']);
    Route::get('/api/tool-push/{id}', [ToolController::class, 'run']);
    // CSV in the tools' layouts: password columns are always empty.
    Route::get('/api/mailboxes/export/{format}', [ToolController::class, 'export'])->where('format', $toolCsv);
});

Route::middleware('role:operator')->group(function () {
    Route::post('/api/tool-accounts/{id}/verify', [ToolController::class, 'verify']);
    Route::post('/api/tool-push/preview', [ToolController::class, 'preview']);
});

Route::middleware('role:admin')->group(function () {
    Route::post('/api/tool-accounts', [ToolController::class, 'store']);
    Route::put('/api/tool-accounts/{id}/key', [ToolController::class, 'key']);
    Route::delete('/api/tool-accounts/{id}', [ToolController::class, 'destroy']);
    Route::post('/api/tool-push', [ToolController::class, 'push']);
});

// Ready-to-import file WITH passwords. Owner only, typed confirmation, 10 per hour, never cached.
Route::post('/api/mailboxes/export/{format}', [ToolController::class, 'exportWithPasswords'])
    ->where('format', $toolCsv)->middleware([PasswordExportLimit::class, 'role:owner']);

// Go-live checklist and warm-up: full mode only (404 "Route not found" in Mailbox mode).
Route::middleware([InsightsFullMode::class, 'role:viewer'])->group(function () {
    Route::get('/api/golive', [GoLiveController::class, 'golive']);
    Route::get('/api/warmup', [GoLiveController::class, 'warmup']);
});
Route::middleware([InsightsFullMode::class, 'role:operator'])->group(function () {
    Route::post('/api/warmup/start', [GoLiveController::class, 'start']);
    Route::post('/api/warmup/stop', [GoLiveController::class, 'stop']);
});
