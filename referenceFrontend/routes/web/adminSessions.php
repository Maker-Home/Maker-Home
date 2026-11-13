<?php

/*
 * The admin screens for sign-in sessions (docs/design.md SEC-21, API-18, SEC-61): the signed-in person's
 * own sessions and personal tokens, ending one or all and making or revoking a token, and resetting
 * another person's second factor. App\Providers\AdminSessionsServiceProvider adds the menu entries.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Sessions\EndAllSignInSessions;
use App\Http\Controllers\Admin\Sessions\EndSignInSession;
use App\Http\Controllers\Admin\Sessions\FindPersonForReset;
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
    Route::get('/secondFactorResets', FindPersonForReset::class)->name('resets');
    Route::post('/secondFactorResets/{personId}', ResetSecondFactor::class)->where('personId', $id)->name('reset');
    Route::delete('/{signInSessionId}', EndSignInSession::class)->where('signInSessionId', $id)->name('end');
});
