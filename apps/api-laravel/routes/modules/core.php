<?php

use App\Http\Controllers\MailboxController;
use App\Http\Controllers\ProviderController;
use App\Http\Controllers\ProvisioningController;
use App\Http\Middleware\RevealPasswordLimit;
use Illuminate\Support\Facades\Route;

/*
 * Core module: mailboxes, SMTP tests, provisioning, bulk allocation, capacity and the mail server inventory sync.
 * Same paths, roles and JSON as apps/api/src/routes/index.ts and routes/scale.ts.
 * The literal paths (export.csv, import, bulk) come before /api/mailboxes/{id} so the id never swallows them.
 */

Route::middleware('role:viewer')->group(function () {

    Route::get('/api/mailboxes', [MailboxController::class, 'index']);
    Route::get('/api/mailboxes/export.csv', [MailboxController::class, 'exportCsv']);
    Route::get('/api/mailboxes/{id}', [MailboxController::class, 'show']);
    Route::get('/api/mailboxes/{id}/volume', [MailboxController::class, 'volume']);
    Route::get('/api/volume', [MailboxController::class, 'volumeOverview']);
    Route::get('/api/test-recipients', [MailboxController::class, 'testRecipients']);

    Route::get('/api/provisioning/batches', [ProvisioningController::class, 'batches']);
    Route::get('/api/provisioning/batches/{id}', [ProvisioningController::class, 'batch']);
});

Route::middleware('role:operator')->group(function () {
    Route::post('/api/mailboxes', [MailboxController::class, 'store']);
    Route::post('/api/mailboxes/import', [MailboxController::class, 'import']);
    Route::post('/api/mailboxes/bulk', [MailboxController::class, 'bulk']);
    Route::patch('/api/mailboxes/{id}', [MailboxController::class, 'update']);
    Route::post('/api/mailboxes/{id}/test', [MailboxController::class, 'test']);
    Route::post('/api/mailboxes/{id}/retry', [MailboxController::class, 'retry']);

    Route::post('/api/provisioning/batches', [ProvisioningController::class, 'createBatch']);
    Route::post('/api/provisioning/jobs/{id}/retry', [ProvisioningController::class, 'retryJob']);
    Route::post('/api/provisioning/jobs/{id}/cancel', [ProvisioningController::class, 'cancelJob']);
    Route::post('/api/provisioning/allocation/plan', [ProvisioningController::class, 'allocationPlan']);
    Route::post('/api/provisioning/allocation/apply', [ProvisioningController::class, 'allocationApply']);
});

Route::middleware('role:admin')->group(function () {
    Route::put('/api/mailboxes/{id}/password', [MailboxController::class, 'password']);
    Route::post('/api/mailboxes/{id}/test-send', [MailboxController::class, 'testSend']);
    Route::put('/api/mailboxes/{id}/forwarding', [MailboxController::class, 'forwarding']);
    Route::post('/api/mailboxes/forwarding', [MailboxController::class, 'forwardingBulk']);
});

// 60 per hour per address, counted before the sign-in check, as before.
Route::post('/api/mailboxes/{id}/reveal-password', [MailboxController::class, 'revealPassword'])->middleware([RevealPasswordLimit::class, 'role:admin']);

// Mail servers are platform-owner only.
Route::middleware('role:owner')->group(function () {
    Route::post('/api/providers/{id}/sync', [ProviderController::class, 'sync']);
});
