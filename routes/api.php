<?php

use App\Http\Controllers\Api\SyncRequestController;
use App\Http\Controllers\Api\SyncUploadController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The sync API of the public server (/api/sync/…)
|--------------------------------------------------------------------------
|
| Used only by the owner's computer (the "worker", see App\Sync\SyncClient): it pulls the repository requests, reports
| their state and uploads the finished repositories as chunked, resumable bundles. Every route needs the shared secret
| (middleware "sync") and exists only in the public role.
|
*/

Route::middleware(['throttle:sync', 'sync'])->prefix('sync')->name('sync.')->group(function () {
    Route::get('requests', [SyncRequestController::class, 'index'])->name('requests');
    Route::post('requests/{repositoryRequest}/claim', [SyncRequestController::class, 'claim'])->name('requests.claim');
    Route::post('requests/{repositoryRequest}/state', [SyncRequestController::class, 'state'])->name('requests.state');
    Route::post('requests/{repositoryRequest}/heartbeat', [SyncRequestController::class, 'heartbeat'])->name('requests.heartbeat');
    Route::post('requests/{repositoryRequest}/release', [SyncRequestController::class, 'release'])->name('requests.release');
    Route::get('repositories', [SyncRequestController::class, 'repositories'])->name('repositories');

    Route::post('uploads', [SyncUploadController::class, 'start'])->name('uploads.start');
    Route::get('uploads/{upload}', [SyncUploadController::class, 'show'])->name('uploads.show');
    Route::put('uploads/{upload}/chunks/{number}', [SyncUploadController::class, 'chunk'])->whereNumber('number')->name('uploads.chunk');
    Route::post('uploads/{upload}/complete', [SyncUploadController::class, 'complete'])->name('uploads.complete');
});
