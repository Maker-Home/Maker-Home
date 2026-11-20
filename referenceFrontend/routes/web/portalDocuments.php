<?php

/*
 * The documents for members (docs/design.md POR-15, CNT-7, SEC-19): the list of those in the menu that
 * the person may read, one document with its text and its files, and one file. Every route passes the
 * sign-in door as pages for members: a visitor who opens one is shown the page that offers joining and
 * the sign-in (App\Http\Controllers\Public\MembersOnly, POR-18) in place of the sign-in form. App\Providers\PortalDocumentsServiceProvider adds the list to the member's menu. The
 * addresses these pages had under /portal/pages, and the search's group of them at /portal/search/pages,
 * each answer a permanent redirect to the same address under its new name
 * (App\Http\Controllers\MovedAddress).
 */

declare(strict_types=1);

use App\Http\Controllers\MovedAddress;
use App\Http\Controllers\Portal\Documents\ShowDocument;
use App\Http\Controllers\Portal\Documents\ShowDocumentFile;
use App\Http\Controllers\Portal\Documents\ShowDocuments;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';

Route::prefix('portal/documents')->middleware(RequireSignIn::ALIAS.':'.RequireSignIn::FOR_MEMBERS)->name('portal.documents')->group(function () use ($id): void {
    Route::get('/', ShowDocuments::class);
    Route::get('/{documentId}', ShowDocument::class)->where('documentId', $id)->name('.show');
    Route::get('/{documentId}/files/{fileId}', ShowDocumentFile::class)->where(['documentId' => $id, 'fileId' => $id])->name('.file');
});

Route::get('portal/pages/{movedRest?}', MovedAddress::class)->where('movedRest', '.*')->defaults(MovedAddress::FROM, 'portal/pages')->defaults(MovedAddress::TO, 'portal/documents')->name('portal.documents.moved');
Route::get('portal/search/pages', MovedAddress::class)->defaults(MovedAddress::FROM, 'portal/search/pages')->defaults(MovedAddress::TO, 'portal/search/documents')->name('portal.search.documents.moved');
