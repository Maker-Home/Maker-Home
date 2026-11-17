<?php

/*
 * Donating (docs/design.md PAY-18, SEC-32), open to anyone: the Donate page, with the donation items anyone
 * may give; the press that starts a donation and goes on to the checkout page; the donation's own page,
 * which the checkout page comes back to, and its press that pays it once more; and the pages of the link
 * in a monthly donation's receipt: the landing at /donate/stop, whose query carries the link's secret
 * once, as the server writes the link, which is exchanged and sent on; the donation's page, with Stop
 * donation; the press that stops it; and the page that says the link does not work. No route asks a
 * sign-in: a donation is reached only through this browser's session, which keeps its secret, and the
 * stop link's token is the credential of its pages. A person signed in gives as themselves.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Donations\GiveDonation;
use App\Http\Controllers\Public\Donations\PayForDonation;
use App\Http\Controllers\Public\Donations\ShowDonate;
use App\Http\Controllers\Public\Donations\ShowDonation;
use App\Http\Controllers\Public\Links\OpenStopDonationLink;
use App\Http\Controllers\Public\Links\ShowStopDonationLink;
use App\Http\Controllers\Public\Links\ShowStopDonationLinkNotWorking;
use App\Http\Controllers\Public\Links\StopDonationByLink;
use Illuminate\Support\Facades\Route;

$purchase = ['purchaseId' => '[A-Za-z0-9]{22}'];
$recurring = ['recurringItemId' => '[A-Za-z0-9]{22}'];

Route::prefix('donate')->name('donate')->group(function () use ($purchase, $recurring): void {
    Route::get('/', ShowDonate::class);
    Route::post('/', GiveDonation::class)->name('.give');
    Route::get('/stop', OpenStopDonationLink::class)->name('.stop.land');
    Route::get('/stop/notWorking', ShowStopDonationLinkNotWorking::class)->name('.stop.notWorking');
    Route::get('/stop/{recurringItemId}', ShowStopDonationLink::class)->where($recurring)->name('.stop.show');
    Route::put('/stop/{recurringItemId}/ending', StopDonationByLink::class)->where($recurring)->name('.stop.end');
    Route::get('/{purchaseId}', ShowDonation::class)->where($purchase)->name('.purchase');
    Route::post('/{purchaseId}/checkouts', PayForDonation::class)->where($purchase)->name('.checkouts');
});
