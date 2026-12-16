<?php

/*
 * The forms of a list's saved views, from the Views menu of its bar (docs/design.md ADM-1, REP-3): Save
 * as new view, a form's own page that the list opens in a modal, with what it sends; Save view; Share and
 * Unshare, one press each; and Delete, from behind the kit's confirm box. Each carries the list's
 * address, and the browser goes back to it after. Beside them, Find a person, the search of the roll that a
 * list's filter of a person opens in a modal, and the choices of a list's filter of a record, which its pill
 * fetches when it is opened.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Lists\DeleteListView;
use App\Http\Controllers\Admin\Lists\FindListPerson;
use App\Http\Controllers\Admin\Lists\SaveListView;
use App\Http\Controllers\Admin\Lists\ShareListView;
use App\Http\Controllers\Admin\Lists\ShowListChoices;
use App\Http\Controllers\Admin\Lists\ShowSaveListView;
use App\Http\Controllers\Admin\Lists\UpdateListView;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/list-views')->middleware(RequireSignIn::ALIAS)->name('admin.listViews.')->group(function () use ($id): void {
    Route::get('/new', ShowSaveListView::class)->name('create');
    Route::match(['GET', 'POST'], '/people', FindListPerson::class)->name('people');
    Route::get('/choices', ShowListChoices::class)->name('choices');
    Route::post('/', SaveListView::class)->name('store');
    Route::patch('/{savedViewId}/sharing', ShareListView::class)->where('savedViewId', $id)->name('share');
    Route::patch('/{savedViewId}/filters', UpdateListView::class)->where('savedViewId', $id)->name('update');
    Route::delete('/{savedViewId}', DeleteListView::class)->where('savedViewId', $id)->name('remove');
});
