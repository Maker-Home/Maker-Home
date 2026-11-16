<?php

/*
 * The pages a pay link opens (docs/design.md PAY-24, SEC-32, D130; decision 57 of the phase 2 plan): the
 * landing at /pay, whose query carries the link's secret once, as the server writes the link, which is
 * exchanged and sent on; the case's page, which shows what is owed and for what; the press that starts its
 * checkout; and the page that says a link does not work. No route asks a sign-in: the link's token is
 * the credential, and a call from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Links\OpenPayLink;
use App\Http\Controllers\Public\Links\PayByLink;
use App\Http\Controllers\Public\Links\ShowPayLink;
use App\Http\Controllers\Public\Links\ShowPayLinkNotWorking;
use Illuminate\Support\Facades\Route;

$id = ['recoveryCaseId' => '[A-Za-z0-9]{22}'];

Route::prefix('pay')->name('payLink.')->group(function () use ($id): void {
    Route::get('/', OpenPayLink::class)->name('land');
    Route::get('/notWorking', ShowPayLinkNotWorking::class)->name('notWorking');
    Route::get('/{recoveryCaseId}', ShowPayLink::class)->where($id)->name('show');
    Route::post('/{recoveryCaseId}/checkouts', PayByLink::class)->where($id)->name('checkouts');
});
