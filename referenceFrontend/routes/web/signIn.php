<?php

/*
 * The frontend's own sign-in pages, and signing out (docs/design.md API-13, API-14, SEC-70, D199). /sign-in is
 * the page, which posts a passkey's answer to /sign-in/passkey and a password to /sign-in/password; its links
 * lead to /sign-in/reset and to /sign-in/link-request, the link form, both pages of the link's own file.
 * /sign-in/finish finishes a sign-in the server says is done, and the link's pages and the second factor's
 * step send a browser there. /sign-in/return is the address the frontend is registered with as a client,
 * exactly, which a code is asked for and exchanged with; a browser that arrives there is told there is nothing
 * to finish. /sign-in-and-security leads a signed-in person to their sign-in security. A sign-out the server
 * could not be told of goes on to /sign-in, which says so.
 */

declare(strict_types=1);

use App\Http\Controllers\SignIn\CompleteSignIn;
use App\Http\Controllers\SignIn\OpenSecurityPage;
use App\Http\Controllers\SignIn\ShowNothingToFinish;
use App\Http\Controllers\SignIn\SignInWithPasskey;
use App\Http\Controllers\SignIn\SignInWithPassword;
use App\Http\Controllers\SignIn\SignOut;
use App\Http\Controllers\SignIn\StartSignIn;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/sign-in', StartSignIn::class)->name('signIn.start');
Route::post('/sign-in/password', SignInWithPassword::class)->name('signIn.password');
Route::post('/sign-in/passkey', SignInWithPasskey::class)->name('signIn.passkey');
Route::get('/sign-in/finish', CompleteSignIn::class)->name('signIn.finish');
Route::get('/sign-in/return', ShowNothingToFinish::class)->name('signIn.return');
Route::post('/sign-out', SignOut::class)->name('signOut');
Route::get('/sign-in-and-security', OpenSecurityPage::class)->middleware(RequireSignIn::ALIAS)->name('signIn.security');
