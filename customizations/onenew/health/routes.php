<?php

use App\Onenew\ProbeController;
use Illuminate\Support\Facades\Route;

// Loaded once by OnenewServiceProvider, outside the web/CSRF middleware group.
Route::middleware('api')->group(function () {
    Route::get('/api/v3/server/probes', [ProbeController::class, 'poll'])->middleware('throttle:onenew-probe-machine');
    Route::post('/api/v3/server/probes/{id}/result', [ProbeController::class, 'result'])->middleware('throttle:onenew-probe-machine');
    Route::get('/api/onenew/user/nodes', [ProbeController::class, 'nodes'])->middleware(['user', 'throttle:onenew-user-nodes']);
    Route::post('/api/onenew/user/nodes/{id}/ai-exit-check', [ProbeController::class, 'startAiExitCheck'])->whereNumber('id')->middleware(['user', 'throttle:onenew-user-nodes']);
    Route::get('/api/onenew/user/nodes/{id}/ai-exit-check/{checkId}', [ProbeController::class, 'pollAiExitCheck'])->whereNumber('id')->middleware(['user', 'throttle:onenew-user-nodes']);
});
