<?php

use App\Http\Controllers\SendingController;
use App\Http\Controllers\SuppressionController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Middleware\SendingFullMode;
use Illuminate\Support\Facades\Route;

/*
 * Sending: the campaign API (/api/v1), bounce and complaint ingestion, the suppression list and the public
 * unsubscribe pages. Ports of apps/api/src/routes/sending.ts and the suppression routes of routes/index.ts.
 * All of it exists only with PRODUCT_MODE=full; in Mailbox mode every route here answers 404 before any
 * sign-in check (SendingFullMode), like a route that was never registered.
 */
Route::middleware(SendingFullMode::class)->group(function () {
    Route::middleware('role:viewer')->group(function () {
        Route::get('/api/v1/mailboxes/sendable', [SendingController::class, 'sendable']);
        Route::get('/api/v1/limits', [SendingController::class, 'limits']);
        Route::post('/api/v1/recipients/validate', [SendingController::class, 'validateRecipients']);
        Route::get('/api/v1/campaigns', [SendingController::class, 'campaigns']);
        Route::get('/api/v1/campaigns/{id}', [SendingController::class, 'campaign']);
        Route::get('/api/v1/campaigns/{id}/messages', [SendingController::class, 'campaignMessages']);
        Route::get('/api/v1/messages/{id}', [SendingController::class, 'message']);
        Route::get('/api/v1/inbound/reports', [SendingController::class, 'inboundReports']);

        Route::get('/api/suppressions', [SuppressionController::class, 'index']);
        Route::get('/api/suppressions/export.csv', [SuppressionController::class, 'export']);
        Route::post('/api/suppressions/check', [SuppressionController::class, 'check']);
    });

    Route::middleware('role:operator')->group(function () {
        Route::post('/api/v1/campaigns', [SendingController::class, 'createCampaign']);
        Route::post('/api/v1/campaigns/{id}/{action}', [SendingController::class, 'campaignAction'])->whereIn('action', ['start', 'pause', 'resume', 'cancel']);
        Route::post('/api/v1/send', [SendingController::class, 'send']);
        Route::post('/api/v1/inbound/raw', [SendingController::class, 'inboundRaw']);
        Route::post('/api/v1/mailboxes/{id}/poll-bounces', [SendingController::class, 'pollBounces']);

        Route::post('/api/suppressions', [SuppressionController::class, 'store']);
        Route::post('/api/suppressions/import', [SuppressionController::class, 'import']);
    });

    Route::middleware('role:admin')->group(function () {
        Route::delete('/api/suppressions/{id}', [SuppressionController::class, 'destroy']);
    });

    // Public: the signed token is the credential. No sign-in, no CSRF token (RFC 8058 one-click POSTs come from mail providers).
    Route::middleware('throttle:30,1')->group(function () {
        Route::get('/u/{token}', [UnsubscribeController::class, 'show']);
        Route::post('/u/{token}', [UnsubscribeController::class, 'unsubscribe']);
    });
});
