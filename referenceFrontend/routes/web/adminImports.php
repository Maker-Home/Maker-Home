<?php

/*
 * The admin screens for imports (docs/design.md MIG-3, MIG-6), under /admin/imports behind the sign-in
 * door. One person is brought up to date (MIG-29) from their own page. Whether the person may use them is the API's answer.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Imports\ShowImportRun;
use App\Http\Controllers\Admin\Imports\ShowImportRuns;
use App\Http\Controllers\Admin\Imports\StartImportRun;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/imports')->middleware(RequireSignIn::ALIAS)->name('admin.imports')->group(function (): void {
    Route::get('/', ShowImportRuns::class)->name('');
    Route::post('/', StartImportRun::class)->name('.start');
    Route::post('/real', [StartImportRun::class, 'real'])->name('.startReal');
    Route::get('/{importRunId}', ShowImportRun::class)->name('.show');
});
