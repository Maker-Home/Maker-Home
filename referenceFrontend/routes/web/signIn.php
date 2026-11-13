<?php

/*
 * The frontend's half of signing in and out (docs/design.md API-14). /signIn/return is the address the
 * frontend is registered with as a client, exactly.
 */

declare(strict_types=1);

use App\Http\Controllers\SignIn\CompleteSignIn;
use App\Http\Controllers\SignIn\SignOut;
use App\Http\Controllers\SignIn\StartSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/signIn', StartSignIn::class)->name('signIn.start');
Route::get('/signIn/return', CompleteSignIn::class)->name('signIn.return');
Route::post('/signOut', SignOut::class)->name('signOut');
