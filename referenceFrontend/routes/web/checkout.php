<?php

/*
 * The checkout every payment goes through, under /checkout and outside /portal and its worker's scope
 * (docs/design.md PAY-2, D222, D228, SEC-18; decisions 23 and 58 of the phase 2 plan): the page of one
 * checkout this browser's session started, its completion and its retry, the two fixed addresses a payment
 * company's own page sends the payer back to, and a payment plugin's own script served from here. A paying
 * page starts the checkout and sends the browser here (App\Services\Checkout\CheckoutStarts). No route
 * asks a sign-in: a checkout is reached only through this session, and a pay link's payer is not signed in.
 */

declare(strict_types=1);

use App\Http\Controllers\Checkout\CancelCheckout;
use App\Http\Controllers\Checkout\CompleteCheckout;
use App\Http\Controllers\Checkout\RetryCheckout;
use App\Http\Controllers\Checkout\ReturnFromCheckout;
use App\Http\Controllers\Checkout\ServeCheckoutScript;
use App\Http\Controllers\Checkout\ShowCheckout;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = ['checkoutId' => Ids::PATTERN];

Route::prefix('checkout')->name('checkout.')->group(function () use ($id): void {
    Route::get('/return', ReturnFromCheckout::class)->name('return');
    Route::get('/cancel', CancelCheckout::class)->name('cancel');
    Route::get('/plugins/{pluginId}/script.js', ServeCheckoutScript::class)->where('pluginId', Ids::PATTERN)->name('script');
    Route::get('/{checkoutId}', ShowCheckout::class)->where($id)->name('show');
    Route::post('/{checkoutId}/completions', CompleteCheckout::class)->where($id)->name('completions');
    Route::post('/{checkoutId}/retries', RetryCheckout::class)->where($id)->name('retries');
});
