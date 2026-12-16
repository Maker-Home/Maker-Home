<?php

/*
 * The admin screens for closures (docs/design.md EVT-27): the closures listed, one closure's page, which
 * steps through the list, the three pages that declare one, each an ordinary form that sends what the pages
 * before it took as hidden fields: the period, the sessions of the period with the announcement, and the
 * check, whose form declares it; and the act's page that lifts one, with its review, each a page of its own,
 * the review's press sent to the act's page's own address, so the dialog that confirms it is the person is
 * drawn over that page.
 * App\Providers\ClosuresAdminServiceProvider adds the menu entry and the list's declaration.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Closures\DeclareClosure;
use App\Http\Controllers\Admin\Closures\LiftClosure;
use App\Http\Controllers\Admin\Closures\ListClosures;
use App\Http\Controllers\Admin\Closures\ReviewClosure;
use App\Http\Controllers\Admin\Closures\ReviewLiftClosure;
use App\Http\Controllers\Admin\Closures\ShowClosure;
use App\Http\Controllers\Admin\Closures\ShowClosureSessions;
use App\Http\Controllers\Admin\Closures\ShowDeclareClosure;
use App\Http\Controllers\Admin\Closures\ShowLiftClosure;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/closures')->middleware(RequireSignIn::ALIAS)->name('admin.closures.')->group(function () use ($id): void {
    Route::get('/', ListClosures::class)->name('index');
    Route::get('/new', ShowDeclareClosure::class)->name('new');
    Route::post('/new/sessions', ShowClosureSessions::class)->name('sessions');
    Route::post('/new/review', ReviewClosure::class)->name('review');
    Route::post('/', DeclareClosure::class)->name('declare');
    Route::get('/{closureId}', ShowClosure::class)->where('closureId', $id)->name('show');
    Route::get('/{closureId}/reopening/new', ShowLiftClosure::class)->where('closureId', $id)->name('reopening');
    Route::post('/{closureId}/reopening/review', ReviewLiftClosure::class)->where('closureId', $id)->name('reviewReopening');
    Route::post('/{closureId}/reopening/new', LiftClosure::class)->where('closureId', $id)->name('lift');
});
