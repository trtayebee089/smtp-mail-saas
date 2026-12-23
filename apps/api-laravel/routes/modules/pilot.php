<?php

use App\Http\Controllers\PilotController;
use App\Http\Middleware\PilotFullMode;
use Illuminate\Support\Facades\Route;

/*
 * Pilot: seed inboxes, placement tests and the go / no-go report (apps/api/src/routes/pilot.ts).
 * Full mode only; in Mailbox mode every path here answers 404 "Route not found".
 */
Route::middleware([PilotFullMode::class, 'role:viewer'])->group(function () {
    Route::get('/api/pilot/seeds', [PilotController::class, 'seeds']);
    Route::get('/api/pilot/placement-tests', [PilotController::class, 'tests']);
    Route::get('/api/pilot/placement-tests/{id}', [PilotController::class, 'test']);
    Route::get('/api/pilot/report', [PilotController::class, 'report']);
    Route::get('/api/pilot/report.md', [PilotController::class, 'reportMarkdown']);
    Route::get('/api/pilot/report.csv', [PilotController::class, 'reportCsv']);
});

Route::middleware([PilotFullMode::class, 'role:operator'])->group(function () {
    Route::post('/api/pilot/seeds/{id}/check', [PilotController::class, 'checkSeed']);
    Route::post('/api/pilot/placement-tests', [PilotController::class, 'createTest']);
    Route::post('/api/pilot/placement-tests/{id}/check', [PilotController::class, 'checkTest']);
    Route::post('/api/pilot/placement-tests/{id}/cancel', [PilotController::class, 'cancelTest']);
});

// Seed inbox credentials are write-only.
Route::middleware([PilotFullMode::class, 'role:admin'])->group(function () {
    Route::post('/api/pilot/seeds', [PilotController::class, 'createSeed']);
    Route::patch('/api/pilot/seeds/{id}', [PilotController::class, 'updateSeed']);
});
