<?php

/*
 * The pages the code of a dearer option opens on the person's own phone (docs/design.md EVT-44, W-134): the
 * landing at /option-payment/{purchaseId}, whose query carries the purchase's secret once, as the code an admin
 * or an instructor shows draws it, which keeps the secret and goes on to the purchase's page; that page, which
 * says what the change costs and pays it at the checkout; and the press that starts the checkout. None asks
 * a sign-in, so a person registered with none pays as a visitor pays for a registration: the purchase's
 * secret is the one thing that reaches the purchase, and the page draws the checkout guard's check where
 * public checkout asks one of its caller (EVT-4, SEC-12).
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Registrations\OpenOptionPayment;
use App\Http\Controllers\Public\Registrations\PayOptionPurchase;
use App\Http\Controllers\Public\Registrations\ShowOptionPayment;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = ['purchaseId' => Ids::PATTERN];

Route::prefix('option-payment')->name('optionPayment.')->group(function () use ($id): void {
    Route::get('/{purchaseId}/open', OpenOptionPayment::class)->where($id)->name('land');
    Route::get('/{purchaseId}', ShowOptionPayment::class)->where($id)->name('show');
    Route::post('/{purchaseId}/checkouts', PayOptionPurchase::class)->where($id)->name('checkouts');
});
