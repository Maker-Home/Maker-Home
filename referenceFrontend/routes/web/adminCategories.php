<?php

/*
 * The admin screens for the categories of session (docs/design.md EVT-29): the categories listed, one made,
 * renamed and retired. Each form is a page of its own that the list opens in a modal.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Categories\CreateCategory;
use App\Http\Controllers\Admin\Categories\ListCategories;
use App\Http\Controllers\Admin\Categories\RenameCategory;
use App\Http\Controllers\Admin\Categories\RetireCategory;
use App\Http\Controllers\Admin\Categories\ShowCreateCategory;
use App\Http\Controllers\Admin\Categories\ShowRenameCategory;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/categories', ListCategories::class)->name('categories.index');
    Route::get('/categories/new', ShowCreateCategory::class)->name('categories.create');
    Route::post('/categories', CreateCategory::class)->name('categories.store');
    Route::get('/categories/{categoryId}/rename', ShowRenameCategory::class)->name('categories.rename');
    Route::patch('/categories/{categoryId}', RenameCategory::class)->name('categories.change');
    Route::delete('/categories/{categoryId}', RetireCategory::class)->name('categories.retire');
});
