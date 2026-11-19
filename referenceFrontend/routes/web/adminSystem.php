<?php

/*
 * The System status page (docs/design.md ADM-17): where the database's migrations stand and how the
 * server's background work is doing, and Try again on a migration whose deferred steps failed. Under
 * /admin, behind the sign-in door; the menu entry is App\Providers\AdminSystemStatusServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\System\RetryMigrationSteps;
use App\Http\Controllers\Admin\System\ShowSystemStatus;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/system')->middleware(RequireSignIn::ALIAS)->name('admin.system')->group(function (): void {
    Route::get('/', ShowSystemStatus::class);
    Route::post('/migrations/{migration}/retry', RetryMigrationSteps::class)
        ->where('migration', '[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]{1,200}')
        ->name('.retry');
});
