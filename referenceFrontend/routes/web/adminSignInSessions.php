<?php

/*
 * The admin's presses on another person's sign-ins (docs/design.md SEC-21, API-18, SEC-61), each from that
 * person's page alone: resetting their second factor (D238), setting a temporary password (SEC-69), ending one or all of their sessions and
 * revoking one of their tokens, none of which has a page or menu entry of its own. A person's own sessions
 * and tokens are the portal's Security page, which the account menu's Sign-in and security leads to.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\People\EndPersonSignInSession;
use App\Http\Controllers\Admin\People\EndPersonSignInSessions;
use App\Http\Controllers\Admin\People\RevokePersonPersonalToken;
use App\Http\Controllers\Admin\SignInSessions\ResetSecondFactor;
use App\Http\Controllers\Admin\SignInSessions\SetTemporaryPassword;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/sign-in-sessions')->middleware(RequireSignIn::ALIAS)->name('admin.signInSessions.')->group(function () use ($id): void {
    Route::post('/second-factor-resets/{personId}', ResetSecondFactor::class)->where('personId', $id)->name('reset');
    Route::post('/temporary-passwords/{personId}', SetTemporaryPassword::class)->where('personId', $id)->name('temporaryPassword');
    Route::delete('/people/{personId}', EndPersonSignInSessions::class)->where('personId', $id)->name('personEndAll');
    Route::delete('/people/{personId}/sign-in-sessions/{signInSessionId}', EndPersonSignInSession::class)->where(['personId' => $id, 'signInSessionId' => $id])->name('personEnd');
    Route::delete('/people/{personId}/personal-tokens/{personalTokenId}', RevokePersonPersonalToken::class)->where(['personId' => $id, 'personalTokenId' => $id])->name('personRevokeToken');
});
