<?php

/*
 * The admin screens for providers (docs/design.md ADM-4, INT-2 to INT-6, INT-11, INT-15), under
 * /admin/providers behind the sign-in door. Whether the person may use them is the API's answer.
 * A form that changes a setting or the state is offered to send again after a fresh proof.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Providers\ChangeProviderSettings;
use App\Http\Controllers\Admin\Providers\ChangeProviderState;
use App\Http\Controllers\Admin\Providers\ShowProvider;
use App\Http\Controllers\Admin\Providers\ShowProviders;
use App\Http\Controllers\Admin\Providers\TestProvider;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/providers')->middleware(RequireSignIn::ALIAS)->name('admin.providers')->group(function (): void {
    Route::get('/', ShowProviders::class)->name('');
    Route::get('/{providerId}', ShowProvider::class)->name('.show');
    Route::put('/{providerId}/settings', ChangeProviderSettings::class)->name('.settings');
    Route::put('/{providerId}/state', ChangeProviderState::class)->name('.state');
    Route::post('/{providerId}/tests', TestProvider::class)->name('.test');
});
