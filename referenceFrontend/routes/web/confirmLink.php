<?php

/*
 * A reauthentication given by an emailed link, for a person whose only reauthentication is one (docs/design.md SEC-59,
 * R91): the dialog's press that asks for the link, where the link lands with its secret in the query,
 * and the page the browser is sent on to, whose address holds none, with the press that gives the reauthentication.
 * The landing and the page after it stand outside the signed-in door: the door would keep the landing's
 * whole address to come back to, and each answers a browser with nobody signed in itself.
 */

declare(strict_types=1);

use App\Http\Controllers\ConfirmLink\OpenReauthenticationLink;
use App\Http\Controllers\ConfirmLink\RequestReauthenticationLink;
use App\Http\Controllers\ConfirmLink\ShowOpenedReauthenticationLink;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::post('/confirm/linkRequest', RequestReauthenticationLink::class)->middleware(RequireSignIn::ALIAS)->name('confirmLink.request');
Route::get('/confirm/link', OpenReauthenticationLink::class)->name('confirmLink.land');
Route::get('/confirm/linkOpened', ShowOpenedReauthenticationLink::class)->name('confirmLink.opened');
