<?php

use App\Onenew\Traffic\DomainAuditController;
use App\Onenew\Traffic\NodeUsersController;
use App\Onenew\Traffic\TrafficController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'admin'])->prefix('/api/onenew/admin/traffic')->group(function () {
    Route::get('/records', [TrafficController::class, 'records']);
    Route::get('/nodes', [TrafficController::class, 'nodes']);
    Route::get('/node-users', [NodeUsersController::class, 'show']);
    Route::get('/multi-node', [NodeUsersController::class, 'multiNode']);
    Route::get('/top-bandwidth', [NodeUsersController::class, 'topBandwidth']);
    Route::get('/domains', [TrafficController::class, 'domains']);
    Route::get('/domain-settings', [DomainAuditController::class, 'settings']);
    Route::put('/domain-settings', [DomainAuditController::class, 'settings']);
    Route::get('/audit-config', [DomainAuditController::class, 'settings']);
    Route::post('/audit-config', [DomainAuditController::class, 'settings']);
});
Route::post('/api/v3/server/domain-audit', [DomainAuditController::class, 'ingest'])->middleware(['api', 'throttle:onenew-domain-audit-machine']);
Route::get('/api/v3/server/domain-audit/config', [DomainAuditController::class, 'configuration'])->middleware(['api', 'throttle:onenew-domain-audit-machine']);
Route::post('/api/v3/server/live-bandwidth', [NodeUsersController::class, 'ingestLiveBandwidth'])->middleware(['api', 'throttle:30,1']);
