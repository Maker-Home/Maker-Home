<?php

/*
 * The portal's installable, offline shell (docs/design.md POR-2, POR-3): the web manifest, the service
 * worker, the generic offline page and the page for a browser the kit cannot serve. None passes the
 * sign-in door: a browser fetches the manifest and the worker's offline page with no cookie, and none
 * reads anything of a person. Each is a route of the frontend, so it carries the policy headers, and the
 * files behind them are under public/assets/portal/.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Shell\ShowManifest;
use App\Http\Controllers\Portal\Shell\ShowOffline;
use App\Http\Controllers\Portal\Shell\ShowServiceWorker;
use App\Http\Controllers\Portal\Shell\ShowUpdateBrowser;
use Illuminate\Support\Facades\Route;

Route::prefix('portal')->name('portal.shell.')->group(function (): void {
    Route::get('/manifest.webmanifest', ShowManifest::class)->name('manifest');
    Route::get('/serviceWorker.js', ShowServiceWorker::class)->name('worker');
    Route::get('/offline', ShowOffline::class)->name('offline');
    Route::get('/updateBrowser', ShowUpdateBrowser::class)->name('updateBrowser');
});
