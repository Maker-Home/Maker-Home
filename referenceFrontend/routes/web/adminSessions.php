<?php

/*
 * The admin screens for sign-in sessions (docs/design.md SEC-21, API-18, SEC-61): the signed-in person's
 * own sessions and personal tokens, ending one or all and making or revoking a token; and, from another
 * person's page alone, resetting their second factor (D238), ending one or all of their sessions and
 * revoking one of their tokens, none of which has a page or menu entry of its own. The person's own sessions are reached from the account menu, not the admin menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\People\EndPersonSignInSession;
use App\Http\Controllers\Admin\People\EndPersonSignInSessions;
use App\Http\Controllers\Admin\People\RevokePersonPersonalToken;
use App\Http\Controllers\Admin\Sessions\EndAllSignInSessions;
use App\Http\Controllers\Admin\Sessions\EndSignInSession;
use App\Http\Controllers\Admin\Sessions\MakePersonalToken;
use App\Http\Controllers\Admin\Sessions\ResetSecondFactor;
use App\Http\Controllers\Admin\Sessions\RevokePersonalToken;
use App\Http\Controllers\Admin\Sessions\ShowSessions;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/sessions')->middleware(RequireSignIn::ALIAS)->name('admin.sessions.')->group(function () use ($id): void {
    Route::get('/', ShowSessions::class)->name('index');
    Route::delete('/', EndAllSignInSessions::class)->name('endAll');
    Route::post('/personalTokens', MakePersonalToken::class)->name('makeToken');
    Route::delete('/personalTokens/{personalTokenId}', RevokePersonalToken::class)->where('personalTokenId', $id)->name('revokeToken');
    Route::post('/secondFactorResets/{personId}', ResetSecondFactor::class)->where('personId', $id)->name('reset');
    Route::delete('/people/{personId}', EndPersonSignInSessions::class)->where('personId', $id)->name('personEndAll');
    Route::delete('/people/{personId}/signInSessions/{signInSessionId}', EndPersonSignInSession::class)->where(['personId' => $id, 'signInSessionId' => $id])->name('personEnd');
    Route::delete('/people/{personId}/personalTokens/{personalTokenId}', RevokePersonPersonalToken::class)->where(['personId' => $id, 'personalTokenId' => $id])->name('personRevokeToken');
    Route::delete('/{signInSessionId}', EndSignInSession::class)->where('signInSessionId', $id)->name('end');
});
