<?php

/*
 * The admin screens for pages (docs/design.md CNT-1 to CNT-4): every page listed; a page created, read
 * as it stands, changed and deleted; its files added, saved and removed; and its versions listed and
 * each read. The page form and the file form are pages of their own, which the list and a page open in
 * a modal. App\Providers\AdminPagesServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Pages\AddPageFile;
use App\Http\Controllers\Admin\Pages\ChangePage;
use App\Http\Controllers\Admin\Pages\CreatePage;
use App\Http\Controllers\Admin\Pages\ListPages;
use App\Http\Controllers\Admin\Pages\ListPageVersions;
use App\Http\Controllers\Admin\Pages\RemovePageFile;
use App\Http\Controllers\Admin\Pages\RetirePage;
use App\Http\Controllers\Admin\Pages\ShowAddPageFile;
use App\Http\Controllers\Admin\Pages\ShowCreatePage;
use App\Http\Controllers\Admin\Pages\ShowEditPage;
use App\Http\Controllers\Admin\Pages\ShowPage;
use App\Http\Controllers\Admin\Pages\ShowPageFile;
use App\Http\Controllers\Admin\Pages\ShowPageVersion;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/pages')->middleware(RequireSignIn::ALIAS)->name('admin.pages.')->group(function () use ($id): void {
    Route::get('/', ListPages::class)->name('index');
    Route::get('/new', ShowCreatePage::class)->name('create');
    Route::post('/', CreatePage::class)->name('store');
    Route::get('/{pageId}', ShowPage::class)->where('pageId', $id)->name('show');
    Route::get('/{pageId}/edit', ShowEditPage::class)->where('pageId', $id)->name('edit');
    Route::patch('/{pageId}', ChangePage::class)->where('pageId', $id)->name('change');
    Route::delete('/{pageId}', RetirePage::class)->where('pageId', $id)->name('retire');
    Route::get('/{pageId}/files/new', ShowAddPageFile::class)->where('pageId', $id)->name('files.create');
    Route::post('/{pageId}/files', AddPageFile::class)->where('pageId', $id)->name('files.store');
    Route::get('/{pageId}/files/{pageFileId}', ShowPageFile::class)->where(['pageId' => $id, 'pageFileId' => $id])->name('file');
    Route::delete('/{pageId}/files/{pageFileId}', RemovePageFile::class)->where(['pageId' => $id, 'pageFileId' => $id])->name('files.remove');
    Route::get('/{pageId}/versions', ListPageVersions::class)->where('pageId', $id)->name('versions');
    Route::get('/{pageId}/versions/{versionNumber}', ShowPageVersion::class)->where(['pageId' => $id, 'versionNumber' => '[1-9][0-9]{0,8}'])->name('version');
});
