<?php

/*
 * The frontend's own sign-in pages, and signing out (docs/design.md API-13, API-14, SEC-70, D199). /signIn
 * is the page, which posts a passkey's answer to /signIn/passkey and a password to /signIn/password; its
 * links lead to /signIn/reset and to /signIn/linkRequest, the link form, both pages of the link's own file. /signIn/finish finishes a sign-in
 * the server says is done, and the link's pages and the second factor's step send a browser there.
 * /signIn/return is the address the frontend is registered with as a client, exactly, which a code is
 * asked for and exchanged with; a browser that arrives there is told there is nothing to finish.
 * /signInAndSecurity leads a signed-in person to their sign-in security. /signOut/notFinished follows a
 * sign-out the server could not be told of.
 */

declare(strict_types=1);

use App\Http\Controllers\SignIn\CompleteSignIn;
use App\Http\Controllers\SignIn\OpenSecurityPage;
use App\Http\Controllers\SignIn\ShowNothingToFinish;
use App\Http\Controllers\SignIn\ShowSignOutNotFinished;
use App\Http\Controllers\SignIn\SignInWithPasskey;
use App\Http\Controllers\SignIn\SignInWithPassword;
use App\Http\Controllers\SignIn\SignOut;
use App\Http\Controllers\SignIn\StartSignIn;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/signIn', StartSignIn::class)->name('signIn.start');
Route::post('/signIn/password', SignInWithPassword::class)->name('signIn.password');
Route::post('/signIn/passkey', SignInWithPasskey::class)->name('signIn.passkey');
Route::get('/signIn/finish', CompleteSignIn::class)->name('signIn.finish');
Route::get('/signIn/return', ShowNothingToFinish::class)->name('signIn.return');
Route::post('/signOut', SignOut::class)->name('signOut');
Route::get('/signOut/notFinished', ShowSignOutNotFinished::class)->name('signOut.notFinished');
Route::get('/signInAndSecurity', OpenSecurityPage::class)->middleware(RequireSignIn::ALIAS)->name('signIn.security');
