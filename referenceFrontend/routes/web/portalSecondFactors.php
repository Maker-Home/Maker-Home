<?php

/*
 * A signed-in person's own authenticator apps and recovery codes, on the frontend's own pages
 * (docs/design.md SEC-2, D199): the page that lists their second factors, an app set up and confirmed with
 * its first code, an app removed, a new set of recovery codes, and Done, which goes on to the page a
 * sign-in kept while a set-up was due. Every route passes the sign-in door. Passkeys have a page of their
 * own, /portal/security/passkeys, which this page links to by its path.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\SecondFactors\BeginAuthenticatorSetUp;
use App\Http\Controllers\Portal\SecondFactors\ConfirmAuthenticatorSetUp;
use App\Http\Controllers\Portal\SecondFactors\FinishSecondFactors;
use App\Http\Controllers\Portal\SecondFactors\MakeRecoveryCodes;
use App\Http\Controllers\Portal\SecondFactors\RemoveAuthenticator;
use App\Http\Controllers\Portal\SecondFactors\ShowAuthenticatorConfirm;
use App\Http\Controllers\Portal\SecondFactors\ShowSecondFactors;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';
$setUpId = '[A-Za-z0-9]{1,64}';

Route::prefix('portal/security/secondFactors')->middleware(RequireSignIn::ALIAS)->name('portal.secondFactors')->group(function () use ($id, $setUpId): void {
    Route::get('/', ShowSecondFactors::class);
    Route::post('/authenticatorSetUps', BeginAuthenticatorSetUp::class)->name('.begin');
    Route::get('/authenticatorSetUps/{setUpId}', ShowAuthenticatorConfirm::class)->where('setUpId', $setUpId)->name('.confirmForm');
    Route::post('/authenticators', ConfirmAuthenticatorSetUp::class)->name('.confirm');
    Route::delete('/authenticators/{authenticatorId}', RemoveAuthenticator::class)->where('authenticatorId', $id)->name('.remove');
    Route::post('/recoveryCodes', MakeRecoveryCodes::class)->name('.makeCodes');
    Route::get('/done', FinishSecondFactors::class)->name('.done');
});
