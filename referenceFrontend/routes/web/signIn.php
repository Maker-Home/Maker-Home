<?php

/*
 * The frontend's half of signing in and out (docs/design.md API-14). /signIn/return is the address the
 * frontend is registered with as a client, exactly. /signInAndSecurity leads a signed-in person to the
 * server's own security page. /signOut/notFinished follows a sign-out whose sign-in session could not be
 * ended, and leads to the sign-in pages' own sign-out.
 */

declare(strict_types=1);

use App\Http\Controllers\SignIn\CompleteSignIn;
use App\Http\Controllers\SignIn\OpenSecurityPage;
use App\Http\Controllers\SignIn\ShowSignOutNotFinished;
use App\Http\Controllers\SignIn\SignOut;
use App\Http\Controllers\SignIn\StartSignIn;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/signIn', StartSignIn::class)->name('signIn.start');
Route::get('/signIn/return', CompleteSignIn::class)->name('signIn.return');
Route::post('/signOut', SignOut::class)->name('signOut');
Route::get('/signOut/notFinished', ShowSignOutNotFinished::class)->name('signOut.notFinished');
Route::get('/signInAndSecurity', OpenSecurityPage::class)->middleware(RequireSignIn::ALIAS)->name('signIn.security');
