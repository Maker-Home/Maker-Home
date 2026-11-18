<?php

/*
 * The admin screens for closures (docs/design.md EVT-27): the closures listed, one closure's page with the
 * form that lifts it, and the three pages that declare one, each an ordinary form that sends what the
 * pages before it took as hidden fields: the period, the events of the period, and the check, whose
 * form declares it. None opens in the modal. App\Providers\ClosuresAdminServiceProvider adds the menu
 * entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Closures\DeclareClosure;
use App\Http\Controllers\Admin\Closures\LiftClosure;
use App\Http\Controllers\Admin\Closures\ListClosures;
use App\Http\Controllers\Admin\Closures\ReviewClosure;
use App\Http\Controllers\Admin\Closures\ShowClosure;
use App\Http\Controllers\Admin\Closures\ShowClosureEvents;
use App\Http\Controllers\Admin\Closures\ShowDeclareClosure;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/closures')->middleware(RequireSignIn::ALIAS)->name('admin.closures.')->group(function () use ($id): void {
    Route::get('/', ListClosures::class)->name('index');
    Route::get('/new', ShowDeclareClosure::class)->name('new');
    Route::post('/new/events', ShowClosureEvents::class)->name('events');
    Route::post('/new/review', ReviewClosure::class)->name('review');
    Route::post('/', DeclareClosure::class)->name('declare');
    Route::get('/{closureId}', ShowClosure::class)->where('closureId', $id)->name('show');
    Route::post('/{closureId}/reopening', LiftClosure::class)->where('closureId', $id)->name('lift');
});
