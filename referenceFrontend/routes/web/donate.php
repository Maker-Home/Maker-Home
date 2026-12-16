<?php

/*
 * Donating (docs/design.md PAY-18), open to anyone: the Donate page, with the donation items anyone may
 * give; the press that starts a donation and goes on to the checkout page; and the donation's own page,
 * which the checkout page comes back to, and its press that pays it once more. No route asks a sign-in: a
 * donation is reached only through this browser's session, which keeps its secret. A person signed in
 * gives as themselves. A recurring donation is stopped signed in, from the Store.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Donations\GiveDonation;
use App\Http\Controllers\Public\Donations\PayForDonation;
use App\Http\Controllers\Public\Donations\ShowDonate;
use App\Http\Controllers\Public\Donations\ShowDonation;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$purchase = ['purchaseId' => Ids::PATTERN];

Route::prefix('donate')->name('donate')->group(function () use ($purchase): void {
    Route::get('/', ShowDonate::class);
    Route::post('/', GiveDonation::class)->name('.give');
    Route::get('/{purchaseId}', ShowDonation::class)->where($purchase)->name('.purchase');
    Route::post('/{purchaseId}/checkouts', PayForDonation::class)->where($purchase)->name('.checkouts');
});
