<?php

/*
 * The pages for members (docs/design.md POR-15, SEC-19): the list of those the person may read, one
 * page with its text and its files, and one file. Every route passes the sign-in door.
 * App\Providers\PortalPagesServiceProvider adds the list to the member's menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Pages\ShowPage;
use App\Http\Controllers\Portal\Pages\ShowPageFile;
use App\Http\Controllers\Portal\Pages\ShowPages;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';

Route::prefix('portal/pages')->middleware(RequireSignIn::ALIAS)->name('portal.pages')->group(function () use ($id): void {
    Route::get('/', ShowPages::class);
    Route::get('/{pageId}', ShowPage::class)->where('pageId', $id)->name('.show');
    Route::get('/{pageId}/files/{pageFileId}', ShowPageFile::class)->where(['pageId' => $id, 'pageFileId' => $id])->name('.file');
});
