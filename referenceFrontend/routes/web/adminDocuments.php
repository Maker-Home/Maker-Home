<?php

/*
 * The admin screens for documents (docs/design.md CNT-1 to CNT-4, CNT-7): every document listed; a
 * document created, read as it stands, its text published as a new version, who can read it changed, put
 * in the menu or taken off it, and deleted; its files added, saved and removed; and its versions listed and
 * each read. Each form is a page of its own, which the list and a document's page open in a modal.
 * App\Providers\AdminDocumentsServiceProvider adds the menu entry. The addresses these screens had under
 * /admin/pages, and the search's group of them at /admin/search/pages, each answer a permanent redirect to
 * the same address under its new name (App\Http\Controllers\MovedAddress).
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Documents\AddDocumentFile;
use App\Http\Controllers\Admin\Documents\ChangeDocument;
use App\Http\Controllers\Admin\Documents\ChangeDocumentAudience;
use App\Http\Controllers\Admin\Documents\ChangeDocumentMenu;
use App\Http\Controllers\Admin\Documents\CreateDocument;
use App\Http\Controllers\Admin\Documents\ListDocuments;
use App\Http\Controllers\Admin\Documents\ListDocumentVersions;
use App\Http\Controllers\Admin\Documents\RemoveDocumentFile;
use App\Http\Controllers\Admin\Documents\RetireDocument;
use App\Http\Controllers\Admin\Documents\ShowAddDocumentFile;
use App\Http\Controllers\Admin\Documents\ShowChangeDocumentAudience;
use App\Http\Controllers\Admin\Documents\ShowCreateDocument;
use App\Http\Controllers\Admin\Documents\ShowDocument;
use App\Http\Controllers\Admin\Documents\ShowDocumentFile;
use App\Http\Controllers\Admin\Documents\ShowDocumentVersion;
use App\Http\Controllers\Admin\Documents\ShowEditDocument;
use App\Http\Controllers\MovedAddress;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/documents')->middleware(RequireSignIn::ALIAS)->name('admin.documents.')->group(function () use ($id): void {
    Route::get('/', ListDocuments::class)->name('index');
    Route::get('/new', ShowCreateDocument::class)->name('create');
    Route::post('/', CreateDocument::class)->name('store');
    Route::get('/{documentId}', ShowDocument::class)->where('documentId', $id)->name('show');
    Route::get('/{documentId}/edit', ShowEditDocument::class)->where('documentId', $id)->name('edit');
    Route::patch('/{documentId}', ChangeDocument::class)->where('documentId', $id)->name('change');
    Route::get('/{documentId}/audience', ShowChangeDocumentAudience::class)->where('documentId', $id)->name('audience');
    Route::patch('/{documentId}/audience', ChangeDocumentAudience::class)->where('documentId', $id)->name('audience.change');
    Route::patch('/{documentId}/menu', ChangeDocumentMenu::class)->where('documentId', $id)->name('menu.change');
    Route::delete('/{documentId}', RetireDocument::class)->where('documentId', $id)->name('retire');
    Route::get('/{documentId}/files/new', ShowAddDocumentFile::class)->where('documentId', $id)->name('files.create');
    Route::post('/{documentId}/files', AddDocumentFile::class)->where('documentId', $id)->name('files.store');
    Route::get('/{documentId}/files/{fileId}', ShowDocumentFile::class)->where(['documentId' => $id, 'fileId' => $id])->name('file');
    Route::delete('/{documentId}/files/{fileId}', RemoveDocumentFile::class)->where(['documentId' => $id, 'fileId' => $id])->name('files.remove');
    Route::get('/{documentId}/versions', ListDocumentVersions::class)->where('documentId', $id)->name('versions');
    Route::get('/{documentId}/versions/{versionNumber}', ShowDocumentVersion::class)->where(['documentId' => $id, 'versionNumber' => '[1-9][0-9]{0,8}'])->name('version');
});

Route::get('admin/pages/{movedRest?}', MovedAddress::class)->where('movedRest', '.*')->defaults(MovedAddress::FROM, 'admin/pages')->defaults(MovedAddress::TO, 'admin/documents')->name('admin.documents.moved');
Route::get('admin/search/pages', MovedAddress::class)->defaults(MovedAddress::FROM, 'admin/search/pages')->defaults(MovedAddress::TO, 'admin/search/documents')->name('admin.search.documents.moved');
