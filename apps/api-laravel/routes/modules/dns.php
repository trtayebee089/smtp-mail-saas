<?php

use App\Http\Controllers\DnsController;
use Illuminate\Support\Facades\Route;

/*
 * DNS module: DNS accounts, plan / approved apply / rollback, record manager, Domain Connect, DKIM keys and the
 * automatic domain setup. Same paths and roles as apps/api/src/routes/scale.ts, connect.ts and index.ts.
 * These routes exist in both product modes, as in the Fastify API.
 */

Route::middleware('role:viewer')->group(function () {
    Route::get('/api/dns-accounts', [DnsController::class, 'accounts']);
    Route::get('/api/dns/providers', [DnsController::class, 'providers']);
    Route::get('/api/dns/overview', [DnsController::class, 'overview']);
    Route::get('/api/domains/{id}/dns-history', [DnsController::class, 'history']);
    Route::get('/api/domains/{id}/dkim', [DnsController::class, 'dkimKeys']);
    Route::get('/api/domains/{id}/dns/domain-connect', [DnsController::class, 'domainConnectHistory']);
});

Route::middleware('role:operator')->group(function () {
    Route::post('/api/dns-accounts/{id}/verify', [DnsController::class, 'verifyAccount']);
    Route::post('/api/dns/auto-link', [DnsController::class, 'autoLink']);
    Route::post('/api/domain-connect/complete', [DnsController::class, 'completeDomainConnect']);
    Route::get('/api/domains/{id}/dns-plan', [DnsController::class, 'plan']);
    Route::get('/api/domains/{id}/dns/connect', [DnsController::class, 'connect']);
    Route::get('/api/domains/{id}/dns/records', [DnsController::class, 'records']);
    Route::post('/api/domains/{id}/auto-setup', [DnsController::class, 'autoSetup']);
});

// Everything that can change DNS, a DNS account or a signing key.
Route::middleware('role:admin')->group(function () {
    Route::post('/api/dns-accounts', [DnsController::class, 'createAccount']);
    Route::put('/api/dns-accounts/{id}/token', [DnsController::class, 'setToken']);
    Route::post('/api/dns-accounts/{id}/writes', [DnsController::class, 'setWrites']);   // enabling is owner-only (checked in the service)
    Route::post('/api/domains/{id}/dns-link', [DnsController::class, 'link']);
    Route::post('/api/domains/{id}/dns-apply', [DnsController::class, 'apply']);
    Route::post('/api/dns-changes/{id}/rollback', [DnsController::class, 'rollback']);
    Route::post('/api/domains/{id}/dkim', [DnsController::class, 'createDkim']);
    Route::post('/api/dkim/{id}/retire', [DnsController::class, 'retireDkim']);
    Route::post('/api/domains/{id}/dns/domain-connect', [DnsController::class, 'startDomainConnect']);
    Route::post('/api/domains/{id}/dns/records', [DnsController::class, 'createRecord']);
    Route::put('/api/domains/{id}/dns/records/{recordId}', [DnsController::class, 'updateRecord']);
    Route::delete('/api/domains/{id}/dns/records/{recordId}', [DnsController::class, 'deleteRecord']);
});
