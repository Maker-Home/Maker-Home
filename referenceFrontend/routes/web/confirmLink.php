<?php

/*
 * A reauthentication given by an emailed link, for a person whose only reauthentication is one (docs/design.md
 * SEC-59, R91): the dialog's press that asks for the link, and where the link lands with its secret in the
 * query, which sends the browser on to the same address with no query, the page with the press that gives the
 * reauthentication. It stands outside the signed-in door: the door would keep the landing's whole address to
 * come back to, and it answers a browser with nobody signed in itself.
 */

declare(strict_types=1);

use App\Http\Controllers\ConfirmLink\OpenReauthenticationLink;
use App\Http\Controllers\ConfirmLink\RequestReauthenticationLink;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::post('/confirm/link-request', RequestReauthenticationLink::class)->middleware(RequireSignIn::ALIAS)->name('confirmLink.request');
Route::get('/confirm/link', OpenReauthenticationLink::class)->name('confirmLink.land');
