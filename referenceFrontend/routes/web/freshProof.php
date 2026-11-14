<?php

/*
 * The round trip to the server's sign-in pages for a fresh proof or the second factor again
 * (docs/design.md SEC-59, SEC-21): the page that leads to the server's page, the address the server
 * sends the browser back to, which the frontend registers as a client, exactly, beside /signIn/return,
 * and where a person comes back once they had to sign in again on the way.
 */

declare(strict_types=1);

use App\Http\Controllers\FreshProof\FinishFreshProof;
use App\Http\Controllers\FreshProof\ResumeAfterSignIn;
use App\Http\Controllers\FreshProof\ShowFreshProof;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/freshProof/prove', ShowFreshProof::class)->middleware(RequireSignIn::ALIAS)->name('freshProof.show');
Route::get('/freshProof/return', FinishFreshProof::class)->middleware(RequireSignIn::ALIAS)->name('freshProof.return');
Route::get('/freshProof/again', ResumeAfterSignIn::class)->middleware(RequireSignIn::ALIAS)->name('freshProof.again');
