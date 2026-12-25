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

    Route::post('/nodes/save', [YamabikoAdminController::class, 'saveNode']);
    Route::post('/nodes/delete', [YamabikoAdminController::class, 'deleteNode']);
    Route::post('/nodes/toggle', [YamabikoAdminController::class, 'toggleNode']);
    Route::post('/nodes/reorder', [YamabikoAdminController::class, 'reorderNodes']);
    Route::get('/nodes/{id}/install-command', [YamabikoAdminController::class, 'nodeInstallCommand'])->whereNumber('id');
    Route::get('/user/{userId}/links', [YamabikoAdminController::class, 'userLinks'])->whereNumber('userId');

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
    Route::get('/server/{id}/master-sync.sh', [YamabikoSyncController::class, 'serverMasterSyncScript'])->whereNumber('id');
    Route::get('/server/{id}/sync-manifest.json', [YamabikoSyncController::class, 'serverSyncManifest'])->whereNumber('id');
    Route::get('/server/{id}/kcp-install.sh', [YamabikoSyncController::class, 'kcpServerInstallScript'])->whereNumber('id');
    Route::get('/server/{id}/kcp-install.ps1', [YamabikoSyncController::class, 'kcpClientInstallScript'])->whereNumber('id');
    Route::get('/server/{id}/kcp-client.yaml', [YamabikoSyncController::class, 'kcpClientYaml'])->whereNumber('id');
    Route::get('/node/{id}/install.sh', [YamabikoSyncController::class, 'nodeServerInstallScript'])->whereNumber('id');
    Route::get('/node/{id}/install.ps1', [YamabikoSyncController::class, 'nodeClientInstallScript'])->whereNumber('id');
    Route::get('/node/{id}/kcp-client.yaml', [YamabikoSyncController::class, 'nodeKcpClientYaml'])->whereNumber('id');
    Route::get('/node/{id}/meter-users.json', [YamabikoSyncController::class, 'nodeMeterUsers'])->whereNumber('id');
    Route::post('/node/{id}/traffic', [YamabikoSyncController::class, 'nodeTrafficReport'])->whereNumber('id');
    Route::post('/node/{id}/landing-health', [YamabikoSyncController::class, 'nodeLandingHealthReport'])->whereNumber('id');
    Route::get('/client/{installToken}/install.ps1', [YamabikoSyncController::class, 'clientInstallScript']);
    Route::get('/client/{installToken}/yamabiko.toml', [YamabikoSyncController::class, 'clientToml']);
    Route::get('/sub/{token}', [YamabikoSyncController::class, 'userSubscription']);
    Route::get('/sub/{token}/kcp-manifest.json', [YamabikoSyncController::class, 'userKcpManifest']);
    Route::get('/sub/{token}/kcp-sync.ps1', [YamabikoSyncController::class, 'userKcpSyncScript']);
    Route::get('/u/{serverId}/{userId}/{sig}/install.ps1', [YamabikoSyncController::class, 'boundUserInstallScript'])->whereNumber(['serverId', 'userId']);
    Route::get('/u/{serverId}/{userId}/{sig}/yamabiko.toml', [YamabikoSyncController::class, 'boundUserToml'])->whereNumber(['serverId', 'userId']);
});
