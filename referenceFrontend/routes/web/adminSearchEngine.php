<?php

/*
 * The admin screen for how search stands, and rebuilding its copy (docs/design.md ADM-13, R602). Under
 * /admin, behind the sign-in door; the menu entry is App\Providers\AdminSearchEngineServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\SearchEngine\RebuildSearchCopy;
use App\Http\Controllers\Admin\SearchEngine\ShowSearchEngine;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/search-engine')->middleware(RequireSignIn::ALIAS)->name('admin.searchEngine')->group(function (): void {
    Route::get('/', ShowSearchEngine::class);
    Route::post('/rebuilds', RebuildSearchCopy::class)->name('.rebuild');
});
