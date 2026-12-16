<?php

/*
 * The presses on a signed-in person's own authenticator apps and recovery codes (docs/design.md SEC-2,
 * D199): an app set up and confirmed with its first code, an app removed, a new set of recovery codes, and
 * Done, which goes on to the page a sign-in kept while a set-up was due. They are listed, and each press
 * is begun, on How you sign in (routes/web/portalSignInSecurity.php), and each comes back there. No page
 * stands at /portal/security/second-factors itself. Every route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\SecondFactors\BeginAuthenticatorSetUp;
use App\Http\Controllers\Portal\SecondFactors\ConfirmAuthenticatorSetUp;
use App\Http\Controllers\Portal\SecondFactors\FinishSecondFactors;
use App\Http\Controllers\Portal\SecondFactors\MakeRecoveryCodes;
use App\Http\Controllers\Portal\SecondFactors\RemoveAuthenticator;
use App\Http\Controllers\Portal\SecondFactors\ShowAuthenticatorConfirm;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;
$setUpId = '[A-Za-z0-9]{1,64}';

Route::prefix('portal/security/second-factors')->middleware(RequireSignIn::ALIAS)->name('portal.secondFactors')->group(function () use ($id, $setUpId): void {
    Route::post('/authenticator-set-ups', BeginAuthenticatorSetUp::class)->name('.begin');
    Route::get('/authenticator-set-ups/{setUpId}', ShowAuthenticatorConfirm::class)->where('setUpId', $setUpId)->name('.confirmForm');
    Route::post('/authenticators', ConfirmAuthenticatorSetUp::class)->name('.confirm');
    Route::delete('/authenticators/{authenticatorId}', RemoveAuthenticator::class)->where('authenticatorId', $id)->name('.remove');
    Route::post('/recovery-codes', MakeRecoveryCodes::class)->name('.makeCodes');
    Route::get('/done', FinishSecondFactors::class)->name('.done');
});
