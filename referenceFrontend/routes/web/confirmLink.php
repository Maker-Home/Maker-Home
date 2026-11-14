<?php

/*
 * A fresh proof given by an emailed link, for a person whose only proof is one (docs/design.md SEC-59,
 * R91): the dialog's press that asks for the link, where the link lands with its secret in the query,
 * and the page the browser is sent on to, whose address holds none, with the press that gives the proof.
 * The landing and the page after it stand outside the signed-in door: the door would keep the landing's
 * whole address to come back to, and each answers a browser with nobody signed in itself.
 */

declare(strict_types=1);

use App\Http\Controllers\ConfirmLink\OpenProofLink;
use App\Http\Controllers\ConfirmLink\RequestProofLink;
use App\Http\Controllers\ConfirmLink\ShowOpenedProofLink;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::post('/confirm/linkRequest', RequestProofLink::class)->middleware(RequireSignIn::ALIAS)->name('confirmLink.request');
Route::get('/confirm/link', OpenProofLink::class)->name('confirmLink.land');
Route::get('/confirm/linkOpened', ShowOpenedProofLink::class)->name('confirmLink.opened');
