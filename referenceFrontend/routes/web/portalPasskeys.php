<?php

/*
 * The presses on a signed-in person's own passkeys and security keys (docs/design.md POR-16, SEC-2,
 * D199): beginning one's set-up, which answers the step that names it, registering what the browser made,
 * which answers the person's new recovery codes once, and removing one. They are listed, and each press
 * is made, on How you sign in (routes/web/portalSignInSecurity.php), and each comes back there. No page
 * stands here of its own. Every route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Passkeys\BeginPasskey;
use App\Http\Controllers\Portal\Passkeys\RegisterPasskey;
use App\Http\Controllers\Portal\Passkeys\RemovePasskey;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/security')->middleware(RequireSignIn::ALIAS)->name('portal.security.')->group(function (): void {
    Route::post('/passkey-set-ups', BeginPasskey::class)->name('passkeys.begin');
    Route::post('/passkeys', RegisterPasskey::class)->name('passkeys.register');
    Route::delete('/passkeys/{passkeyId}', RemovePasskey::class)->where('passkeyId', Ids::PATTERN)->name('passkeys.remove');
});
