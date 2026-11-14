<?php

/*
 * A signed-in person's own passkeys and security keys, on the portal's security pages (docs/design.md
 * POR-16, SEC-2, D199): the list, beginning one's set-up, registering what the browser made, which
 * answers the person's new recovery codes once, and removing one. Every route passes the sign-in door.
 * The page of the second factors, /portal/security/secondFactors, leads here, and this page leads back
 * to it by that path.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Passkeys\BeginPasskey;
use App\Http\Controllers\Portal\Passkeys\RegisterPasskey;
use App\Http\Controllers\Portal\Passkeys\RemovePasskey;
use App\Http\Controllers\Portal\Passkeys\ShowPasskeys;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/security')->middleware(RequireSignIn::ALIAS)->name('portal.security.')->group(function (): void {
    Route::get('/passkeys', ShowPasskeys::class)->name('passkeys');
    Route::post('/passkeySetUps', BeginPasskey::class)->name('passkeys.begin');
    Route::post('/passkeys', RegisterPasskey::class)->name('passkeys.register');
    Route::delete('/passkeys/{passkeyId}', RemovePasskey::class)->where('passkeyId', '[A-Za-z0-9]{22,64}')->name('passkeys.remove');
});
