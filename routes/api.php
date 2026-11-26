<?php

use App\Http\Controllers\Api\SyncController;
use App\Http\Middleware\DeviceAuth;
use Illuminate\Support\Facades\Route;

// Prefix /api/v1 (bootstrap/app.php). Contract: docs/api.md.

Route::middleware('throttle:30,1')->group(function () {
    Route::post('/pair/start', [SyncController::class, 'pairStart']);
    Route::post('/pair/poll', [SyncController::class, 'pairPoll'])->withoutMiddleware('throttle:30,1')->middleware('throttle:120,1');
});

Route::middleware([DeviceAuth::class, 'throttle:600,1'])->group(function () {
    Route::get('/me', [SyncController::class, 'me']);
    Route::get('/folders', [SyncController::class, 'folders']);
    Route::get('/changes', [SyncController::class, 'changes']);
    Route::post('/files/intent', [SyncController::class, 'intent']);
    Route::post('/files/commit', [SyncController::class, 'commit']);
    Route::get('/files/versions/{versionId}/download', [SyncController::class, 'download'])->whereNumber('versionId');
    Route::post('/files/delete', [SyncController::class, 'delete']);
    Route::post('/heartbeat', [SyncController::class, 'heartbeat']);
    Route::get('/browse', [SyncController::class, 'browse']);
    Route::get('/pairings/pending', [SyncController::class, 'pendingPairings']);
    Route::post('/pairings/{code}/approve', [SyncController::class, 'approvePairing']);
    Route::post('/pairings/{code}/deny', [SyncController::class, 'denyPairing']);
});
