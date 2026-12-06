<?php

/*
 * The admin screens for documents (docs/design.md CNT-1 to CNT-4, CNT-7, AGR-1 to AGR-3): every document
 * listed, its page stepping through the list it was opened from; a document created on a new document's
 * page; one document's page, which is its form, saved by its Save: the title and the text or the web
 * address, published as a new version, who can read it, whether it is in the menu, and whether it must be
 * signed, with its terms; an agreement's next version published on a page of its own, Publish version;
 * deleted; its files added, saved and removed, each from the page's Files card, Add file in a modal; and
 * its versions listed on its page, the older ones folded, each read, stepping by their numbers, with the files each held, and one nobody signed that is not current deleted. App\Providers\AdminDocumentsServiceProvider
 * adds the menu entry. The addresses these screens had under /admin/pages, and the search's group of them
 * at /admin/search/pages, each answer a permanent redirect to the same address under its new name
 * (App\Http\Controllers\MovedAddress). Every address the agreements had under /admin/agreements answers a
 * permanent redirect to the list of the documents that must be signed
 * (App\Http\Controllers\Admin\Documents\AgreementsMoved).
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Documents\AddDocumentFile;
use App\Http\Controllers\Admin\Documents\AgreementsMoved;
use App\Http\Controllers\Admin\Documents\ChangeDocument;
use App\Http\Controllers\Admin\Documents\CreateDocument;
use App\Http\Controllers\Admin\Documents\DeleteDocumentVersion;
use App\Http\Controllers\Admin\Documents\ListDocuments;
use App\Http\Controllers\Admin\Documents\PublishDocumentVersion;
use App\Http\Controllers\Admin\Documents\RemoveDocumentFile;
use App\Http\Controllers\Admin\Documents\RetireDocument;
use App\Http\Controllers\Admin\Documents\ShowAddDocumentFile;
use App\Http\Controllers\Admin\Documents\ShowCreateDocument;
use App\Http\Controllers\Admin\Documents\ShowDocument;
use App\Http\Controllers\Admin\Documents\ShowDocumentFile;
use App\Http\Controllers\Admin\Documents\ShowDocumentVersion;
use App\Http\Controllers\Admin\Documents\ShowDocumentVersionFile;
use App\Http\Controllers\Admin\Documents\ShowPublishDocumentVersion;
use App\Http\Controllers\MovedAddress;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/documents')->middleware(RequireSignIn::ALIAS)->name('admin.documents.')->group(function () use ($id): void {
    Route::get('/', ListDocuments::class)->name('index');
    Route::get('/new', ShowCreateDocument::class)->name('create');
    Route::post('/', CreateDocument::class)->name('store');
    Route::get('/{documentId}', ShowDocument::class)->where('documentId', $id)->name('show');
    Route::patch('/{documentId}', ChangeDocument::class)->where('documentId', $id)->name('change');
    Route::delete('/{documentId}', RetireDocument::class)->where('documentId', $id)->name('retire');
    Route::get('/{documentId}/files/new', ShowAddDocumentFile::class)->where('documentId', $id)->name('files.create');
    Route::post('/{documentId}/files', AddDocumentFile::class)->where('documentId', $id)->name('files.store');
    Route::get('/{documentId}/files/{fileId}', ShowDocumentFile::class)->where(['documentId' => $id, 'fileId' => $id])->name('file');
    Route::delete('/{documentId}/files/{fileId}', RemoveDocumentFile::class)->where(['documentId' => $id, 'fileId' => $id])->name('files.remove');
    Route::get('/{documentId}/versions/new', ShowPublishDocumentVersion::class)->where('documentId', $id)->name('versions.create');
    Route::post('/{documentId}/versions', PublishDocumentVersion::class)->where('documentId', $id)->name('versions.store');
    Route::get('/{documentId}/versions/{versionNumber}', ShowDocumentVersion::class)->where(['documentId' => $id, 'versionNumber' => '[1-9][0-9]{0,8}'])->name('version');
    Route::delete('/{documentId}/versions/{versionNumber}', DeleteDocumentVersion::class)->where(['documentId' => $id, 'versionNumber' => '[1-9][0-9]{0,8}'])->name('versions.delete');
    Route::get('/{documentId}/versions/{versionNumber}/files/{fileId}', ShowDocumentVersionFile::class)->where(['documentId' => $id, 'versionNumber' => '[1-9][0-9]{0,8}', 'fileId' => $id])->name('versions.file');
});

Route::get('admin/pages/{movedRest?}', MovedAddress::class)->where('movedRest', '.*')->defaults(MovedAddress::FROM, 'admin/pages')->defaults(MovedAddress::TO, 'admin/documents')->name('admin.documents.moved');
Route::get('admin/search/pages', MovedAddress::class)->defaults(MovedAddress::FROM, 'admin/search/pages')->defaults(MovedAddress::TO, 'admin/search/documents')->name('admin.search.documents.moved');
Route::get('admin/agreements/{movedRest?}', AgreementsMoved::class)->where('movedRest', '.*')->name('admin.agreements.moved');
