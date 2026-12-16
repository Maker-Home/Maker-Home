<?php

/*
 * The pages the link in a no-show's notice opens (docs/design.md EVT-22, SEC-32): the landing at
 * /no-show-appeals/open, whose query carries the link's secret once, as the server writes the link, which is
 * exchanged and sent on; the appeal's page, with Send appeal; and the press that sends it. A link that can't
 * be used any more is said so at its own address. No route asks a sign-in: the link's token is the credential,
 * and a call from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\NoShowAppeals\OpenNoShowAppealLink;
use App\Http\Controllers\Public\NoShowAppeals\SendNoShowAppealLink;
use App\Http\Controllers\Public\NoShowAppeals\ShowNoShowAppealLink;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = ['registrationId' => Ids::PATTERN];

Route::prefix('no-show-appeals')->name('noShowAppealLinks.')->group(function () use ($id): void {
    Route::get('/open', OpenNoShowAppealLink::class)->name('open');
    Route::get('/{registrationId}', ShowNoShowAppealLink::class)->where($id)->name('show');
    Route::post('/{registrationId}', SendNoShowAppealLink::class)->where($id)->name('send');
});
