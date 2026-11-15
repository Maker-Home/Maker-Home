<?php

/*
 * The admin screens for the categories of event (docs/design.md EVT-29): the categories listed, one made,
 * renamed and retired. Each form is a page of its own that the list opens in a modal.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\EventCategories\CreateEventCategory;
use App\Http\Controllers\Admin\EventCategories\ListEventCategories;
use App\Http\Controllers\Admin\EventCategories\RenameEventCategory;
use App\Http\Controllers\Admin\EventCategories\RetireEventCategory;
use App\Http\Controllers\Admin\EventCategories\ShowCreateEventCategory;
use App\Http\Controllers\Admin\EventCategories\ShowRenameEventCategory;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/eventCategories', ListEventCategories::class)->name('eventCategories.index');
    Route::get('/eventCategories/new', ShowCreateEventCategory::class)->name('eventCategories.create');
    Route::post('/eventCategories', CreateEventCategory::class)->name('eventCategories.store');
    Route::get('/eventCategories/{eventCategoryId}/rename', ShowRenameEventCategory::class)->name('eventCategories.rename');
    Route::patch('/eventCategories/{eventCategoryId}', RenameEventCategory::class)->name('eventCategories.change');
    Route::delete('/eventCategories/{eventCategoryId}', RetireEventCategory::class)->name('eventCategories.retire');
});
