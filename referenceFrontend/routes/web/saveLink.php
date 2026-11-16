<?php

/*
 * The pages a link that saves a card opens (docs/design.md PAY-49, SEC-32, D130, D227): the landing at
 * /saveCard, whose query carries the link's secret once, as the server writes the link, which is exchanged
 * and sent on; the request's page, which names nobody and says what saving a card agrees to; the press that
 * starts its checkout; and the page that says a link does not work. No route asks a sign-in: the link's
 * token is the credential, and a call from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\SaveLink\OpenSaveLink;
use App\Http\Controllers\Public\SaveLink\SaveCardByLink;
use App\Http\Controllers\Public\SaveLink\ShowSaveLink;
use App\Http\Controllers\Public\SaveLink\ShowSaveLinkNotWorking;
use Illuminate\Support\Facades\Route;

$id = ['methodRequestId' => '[A-Za-z0-9]{22}'];

Route::prefix('saveCard')->name('saveLink.')->group(function () use ($id): void {
    Route::get('/', OpenSaveLink::class)->name('land');
    Route::get('/notWorking', ShowSaveLinkNotWorking::class)->name('notWorking');
    Route::get('/{methodRequestId}', ShowSaveLink::class)->where($id)->name('show');
    Route::post('/{methodRequestId}/checkouts', SaveCardByLink::class)->where($id)->name('checkouts');
});
