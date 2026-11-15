<?php

/*
 * The admin screen of the readers (docs/design.md R576, D240, API-22): the keys that make access checks,
 * the form that puts one in a demonstration, putting it in one and taking it out.
 * App\Providers\AdminReadersServiceProvider adds the menu entry. Each reader's own page is its key's, under
 * routes/web/adminKeys.php.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Readers\EndDemonstration;
use App\Http\Controllers\Admin\Readers\ListReaders;
use App\Http\Controllers\Admin\Readers\ShowStartDemonstration;
use App\Http\Controllers\Admin\Readers\StartDemonstration;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/readers')->middleware(RequireSignIn::ALIAS)->name('admin.readers.')->group(function () use ($id): void {
    Route::get('/', ListReaders::class)->name('index');
    Route::get('/{integrationKeyId}/demonstration', ShowStartDemonstration::class)->where('integrationKeyId', $id)->name('demonstration');
    Route::put('/{integrationKeyId}/demonstration', StartDemonstration::class)->where('integrationKeyId', $id)->name('demonstrate');
    Route::delete('/{integrationKeyId}/demonstration', EndDemonstration::class)->where('integrationKeyId', $id)->name('endDemonstration');
});
