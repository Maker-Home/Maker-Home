<?php

/*
 * The admin screens for imports (docs/design.md MIG-3, MIG-6), under /admin/imports behind the sign-in
 * door. A record a run could not place is linked to a person by hand from its row on the run's page
 * (MIG-25): the person is found by search and named on a confirm before the link is sent, and a link made
 * by mistake is undone from the same row. A record the source no longer gives is settled from its row.
 * One person is brought up to date (MIG-29) from their own page. Whether the person may use them is the API's answer.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Imports\ConfirmImportLink;
use App\Http\Controllers\Admin\Imports\FindPersonToLink;
use App\Http\Controllers\Admin\Imports\LinkImportedRecord;
use App\Http\Controllers\Admin\Imports\SettleGoneImportRecord;
use App\Http\Controllers\Admin\Imports\ShowImportRun;
use App\Http\Controllers\Admin\Imports\ShowImportRuns;
use App\Http\Controllers\Admin\Imports\StartImportRun;
use App\Http\Controllers\Admin\Imports\UnlinkImportedRecord;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/imports')->middleware(RequireSignIn::ALIAS)->name('admin.imports')->group(function (): void {
    Route::get('/', ShowImportRuns::class)->name('');
    Route::post('/', StartImportRun::class)->name('.start');
    Route::post('/real', [StartImportRun::class, 'real'])->name('.startReal');
    Route::get('/{importRunId}', ShowImportRun::class)->name('.show');
    Route::get('/{importRunId}/links', FindPersonToLink::class)->name('.findPerson');
    Route::get('/{importRunId}/links/{personId}', ConfirmImportLink::class)->name('.confirmLink');
    Route::post('/{importRunId}/links/{personId}', LinkImportedRecord::class)->name('.link');
    Route::delete('/{importRunId}/links/{personId}', UnlinkImportedRecord::class)->name('.unlink');
    Route::post('/{importRunId}/settlements', SettleGoneImportRecord::class)->name('.settle');
});
