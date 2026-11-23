<?php

/*
 * The admin pages of directory syncs (docs/design.md SLK-4): the Channels page, the form that makes a
 * channel a directory sync, and deleting one. App\Providers\AdminDirectorySyncsServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\DirectorySyncs\AddDirectorySync;
use App\Http\Controllers\Admin\DirectorySyncs\ListDirectorySyncs;
use App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync;
use App\Http\Controllers\Admin\DirectorySyncs\ShowDirectorySyncForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/directorySyncs')->middleware(RequireSignIn::ALIAS)->name('admin.directorySyncs.')->group(function (): void {
    Route::get('/', ListDirectorySyncs::class)->name('index');
    Route::get('/new', ShowDirectorySyncForm::class)->name('new');
    Route::post('/', AddDirectorySync::class)->name('add');
    Route::delete('/{directorySyncId}', RemoveDirectorySync::class)->where('directorySyncId', '[A-Za-z0-9]{22,64}')->name('remove');
});
