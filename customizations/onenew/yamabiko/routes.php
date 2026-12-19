<?php

use App\Onenew\Yamabiko\YamabikoAdminController;
use App\Onenew\Yamabiko\YamabikoSyncController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'admin'])->prefix('/api/onenew/admin/yamabiko')->group(function () {
    Route::get('/overview', [YamabikoAdminController::class, 'overview']);
    Route::post('/settings', [YamabikoAdminController::class, 'saveSettings']);

    Route::post('/servers/save', [YamabikoAdminController::class, 'saveServer']);
    Route::post('/servers/delete', [YamabikoAdminController::class, 'deleteServer']);
    Route::post('/servers/rotate-token', [YamabikoAdminController::class, 'rotateServerToken']);
    Route::get('/servers/{id}/install-command', [YamabikoAdminController::class, 'installCommand'])->whereNumber('id');

    Route::post('/peers/save', [YamabikoAdminController::class, 'savePeer']);
    Route::post('/peers/delete', [YamabikoAdminController::class, 'deletePeer']);
    Route::post('/peers/toggle', [YamabikoAdminController::class, 'togglePeer']);
    Route::post('/peers/renew', [YamabikoAdminController::class, 'renewPeer']);
    Route::post('/peers/rotate-credentials', [YamabikoAdminController::class, 'rotatePeerCredentials']);
    Route::get('/peers/{id}/export', [YamabikoAdminController::class, 'exportPeer'])->whereNumber('id');
});

Route::middleware(['api'])->prefix('/api/onenew/yamabiko')->group(function () {
    Route::get('/server/{id}/peers.toml', [YamabikoSyncController::class, 'peersToml'])->whereNumber('id');
    Route::get('/server/{id}/install.sh', [YamabikoSyncController::class, 'serverInstallScript'])->whereNumber('id');
    Route::get('/client/{installToken}/install.ps1', [YamabikoSyncController::class, 'clientInstallScript']);
    Route::get('/client/{installToken}/yamabiko.toml', [YamabikoSyncController::class, 'clientToml']);
});
