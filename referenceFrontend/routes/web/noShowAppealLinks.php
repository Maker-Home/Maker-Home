<?php

/*
 * The pages the link in a no-show's notice opens (docs/design.md EVT-22, SEC-32): the landing at
 * /noShowAppeals/open, whose query carries the link's secret once, as the server writes the link, which is
 * exchanged and sent on; the appeal's page, with Send appeal; the press that sends it; and the page that
 * says the link can't be used any more. No route asks a sign-in: the link's token is the credential, and a
 * call from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\NoShowAppeals\OpenNoShowAppealLink;
use App\Http\Controllers\Public\NoShowAppeals\SendNoShowAppealLink;
use App\Http\Controllers\Public\NoShowAppeals\ShowNoShowAppealLink;
use App\Http\Controllers\Public\NoShowAppeals\ShowNoShowAppealLinkNotWorking;
use Illuminate\Support\Facades\Route;

$id = ['eventRegistrationId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('noShowAppeals')->name('noShowAppealLinks.')->group(function () use ($id): void {
    Route::get('/open', OpenNoShowAppealLink::class)->name('open');
    Route::get('/notWorking', ShowNoShowAppealLinkNotWorking::class)->name('notWorking');
    Route::get('/{eventRegistrationId}', ShowNoShowAppealLink::class)->where($id)->name('show');
    Route::post('/{eventRegistrationId}', SendNoShowAppealLink::class)->where($id)->name('send');
});
