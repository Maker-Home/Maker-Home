<?php

/*
 * A fresh proof (docs/design.md SEC-59): the page that leads to the server's proof page, and the address
 * the server sends the browser back to once the proof is given, which the frontend registers as a client,
 * exactly, beside /signIn/return.
 */

declare(strict_types=1);

use App\Http\Controllers\FreshProof\FinishFreshProof;
use App\Http\Controllers\FreshProof\ShowFreshProof;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/freshProof/prove', ShowFreshProof::class)->middleware(RequireSignIn::ALIAS)->name('freshProof.show');
Route::get('/freshProof/return', FinishFreshProof::class)->middleware(RequireSignIn::ALIAS)->name('freshProof.return');
