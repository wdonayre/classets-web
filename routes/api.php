<?php

use App\Http\Controllers\Api\DirectController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Middleware\DeviceAuth;
use Illuminate\Support\Facades\Route;

// Prefix /api/v1 (bootstrap/app.php). Contract: docs/api.md.

Route::post('/pair/start', [SyncController::class, 'pairStart'])->middleware('throttle:pair-start');
Route::post('/pair/poll', [SyncController::class, 'pairPoll'])->middleware('throttle:pair-poll');

Route::middleware([DeviceAuth::class, 'throttle:device'])->group(function () {
    Route::get('/me', [SyncController::class, 'me']);
    Route::get('/folders', [SyncController::class, 'folders']);
    Route::get('/changes', [SyncController::class, 'changes']);
    Route::post('/files/intent', [SyncController::class, 'intent']);
    Route::post('/files/commit', [SyncController::class, 'commit']);
    Route::get('/files/versions/{versionId}/download', [SyncController::class, 'download'])->whereNumber('versionId');
    Route::post('/files/delete', [SyncController::class, 'delete']);
    Route::post('/heartbeat', [SyncController::class, 'heartbeat']);
    Route::post('/direct/hello', [DirectController::class, 'hello']);
    Route::post('/direct/ticket', [DirectController::class, 'ticket']);
    Route::post('/direct/done', [DirectController::class, 'done']);
    Route::get('/browse', [SyncController::class, 'browse']);
    Route::get('/files/search', [SyncController::class, 'search']);
    Route::get('/pairings/pending', [SyncController::class, 'pendingPairings']);
    Route::get('/pairings/{code}', [SyncController::class, 'lookupPairing']);
    Route::post('/pairings/{code}/approve', [SyncController::class, 'approvePairing']);
    Route::post('/pairings/{code}/deny', [SyncController::class, 'denyPairing']);
});
