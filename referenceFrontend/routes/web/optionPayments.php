<?php

/*
 * The pages the code of a dearer option opens on the person's own phone (docs/design.md EVT-44, W-134): the
 * landing at /optionPayment/{purchaseId}, whose query carries the purchase's secret once, as the code an admin
 * or an instructor shows draws it, which keeps the secret and goes on to the purchase's page; that page, which
 * says what the change costs and pays it at the checkout; and the press that starts the checkout. Each asks
 * a sign-in, so the checkout is started by somebody and no check of a visitor is drawn; the purchase's
 * secret is what reaches the purchase.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Registrations\OpenOptionPayment;
use App\Http\Controllers\Public\Registrations\PayOptionPurchase;
use App\Http\Controllers\Public\Registrations\ShowOptionPayment;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = ['purchaseId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('optionPayment')->middleware(RequireSignIn::ALIAS)->name('optionPayment.')->group(function () use ($id): void {
    Route::get('/{purchaseId}/open', OpenOptionPayment::class)->where($id)->name('land');
    Route::get('/{purchaseId}', ShowOptionPayment::class)->where($id)->name('show');
    Route::post('/{purchaseId}/checkouts', PayOptionPurchase::class)->where($id)->name('checkouts');
});
