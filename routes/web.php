<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\ApproveController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DevicesController;
use App\Http\Controllers\FilesController;
use App\Http\Controllers\LocalBlobController;
use App\Http\Controllers\PeopleController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect(auth()->check() ? '/files' : '/sign-in'))->name('home');

Route::middleware('guest')->group(function () {
    Route::get('/sign-in', [AuthController::class, 'showSignIn'])->name('login');
    Route::post('/sign-in', [AuthController::class, 'signIn'])->middleware('throttle:sign-in');
    Route::get('/sign-up', [AuthController::class, 'showSignUp'])->name('register');
    Route::post('/sign-up', [AuthController::class, 'signUp'])->middleware('throttle:sign-up');
});

// Device approval page: guests are sent to sign in and brought back.
Route::get('/approve', [ApproveController::class, 'show'])->middleware('auth')->name('approve');

Route::middleware('auth')->group(function () {
    Route::post('/sign-out', [AuthController::class, 'signOut'])->name('logout');
    Route::post('/workspace/{workspace}', [SettingsController::class, 'switchWorkspace']);

    Route::get('/files/{path?}', [FilesController::class, 'index'])->where('path', '.*')->name('files');
    Route::get('/file/{file}', [FilesController::class, 'details']);
    Route::get('/file/{file}/view', [FilesController::class, 'view'])->name('file.view');
    Route::get('/search', [SearchController::class, 'search'])->middleware('throttle:120,1');
    Route::get('/tags', [SearchController::class, 'tags']);
    Route::post('/tags/apply', [SearchController::class, 'apply']);
    Route::post('/tags/{tag}/remove', [SearchController::class, 'remove']);
    Route::post('/settings/tags/{tag}', [SearchController::class, 'update']);
    Route::post('/settings/tags/{tag}/delete', [SearchController::class, 'destroy']);
    Route::post('/web-upload/intent', [FilesController::class, 'uploadIntent']);
    Route::post('/web-upload/commit', [FilesController::class, 'uploadCommit']);
    Route::get('/download/{version}', [FilesController::class, 'download'])->name('download');
    Route::post('/file/{file}/trash', [FilesController::class, 'trash']);
    Route::post('/file/{file}/restore', [FilesController::class, 'restore']);
    Route::post('/file/{file}/purge', [FilesController::class, 'purge']);
    Route::post('/trash/empty', [FilesController::class, 'emptyTrash']);
    Route::post('/folders', [FilesController::class, 'createFolder']);
    Route::post('/folders/{folder}/travel', [FilesController::class, 'setTravel']);
    Route::get('/trash', [FilesController::class, 'trashIndex']);

    Route::post('/approve', [ApproveController::class, 'decide']);

    Route::get('/devices', [DevicesController::class, 'index']);
    Route::post('/devices/{device}/revoke', [DevicesController::class, 'revoke']);
    Route::post('/devices/{device}/rules', [DevicesController::class, 'rules']);
    Route::post('/pairings/{code}/approve', [DevicesController::class, 'approvePending']);
    Route::post('/pairings/{code}/deny', [DevicesController::class, 'denyPending']);

    Route::get('/people', [PeopleController::class, 'index']);
    Route::post('/people/invite', [PeopleController::class, 'invite']);
    Route::post('/people/{user}/role', [PeopleController::class, 'role']);
    Route::post('/people/{user}/remove', [PeopleController::class, 'remove']);
    Route::post('/access', [PeopleController::class, 'access']);

    Route::get('/activity', [ActivityController::class, 'index']);

    Route::get('/settings', [SettingsController::class, 'index']);
    Route::post('/settings/workspace', [SettingsController::class, 'workspace']);
    Route::post('/settings/storage', [SettingsController::class, 'storage']);
    Route::post('/settings/storage/test', [SettingsController::class, 'testStorage']);
});

// Platform admin: superadmins only (everyone else gets 404). Set with `php artisan classets:superadmin`.
Route::middleware(['auth', 'superadmin'])->prefix('admin')->group(function () {
    Route::get('/', fn () => redirect('/admin/users'));
    Route::get('/users', [AdminController::class, 'users']);
    Route::get('/users/{user}', [AdminController::class, 'user']);
    Route::get('/organizations', [AdminController::class, 'organizations']);
    Route::post('/workspaces/{workspace}', [AdminController::class, 'updateWorkspace']);
    Route::get('/storage', [AdminController::class, 'storage']);
    Route::post('/storage', [AdminController::class, 'saveStorage']);
    Route::post('/storage/test', [AdminController::class, 'testStorage']);
});

// Local storage stand-in: signed, expiring, one-object links (see LocalBlobStore).
Route::put('/blob/put', [LocalBlobController::class, 'put'])->middleware('signed')->name('blob.put');
Route::get('/blob/get', [LocalBlobController::class, 'get'])->middleware('signed')->name('blob.get');
Route::get('/thumb/{blob}', [LocalBlobController::class, 'thumb'])->middleware('signed')->name('thumbs.show');
Route::get('/preview/{blob}', [LocalBlobController::class, 'preview'])->middleware('signed')->name('previews.show');
