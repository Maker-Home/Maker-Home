<?php

/*
 * A person's credit paid out on the admin's money screens (docs/design.md PAY-5, PAY-41), in two steps, the
 * order and its confirmation.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\Accounts\ConfirmPayout;
use App\Http\Controllers\Admin\Money\Accounts\OrderPayout;
use App\Http\Controllers\Admin\Money\Accounts\ShowOrderPayout;
use App\Http\Controllers\Admin\Money\Accounts\ShowPayoutOrder;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/people/{personId}/credit-payouts/new', ShowOrderPayout::class)->where('personId', $id)->name('accounts.payout');
    Route::post('/people/{personId}/credit-payouts', OrderPayout::class)->where('personId', $id)->name('accounts.orderPayout');
    Route::get('/credit-payouts/{creditPayoutOrderId}', ShowPayoutOrder::class)->where('creditPayoutOrderId', $id)->name('creditPayouts.show');
    Route::post('/credit-payouts/{creditPayoutOrderId}/confirmation', ConfirmPayout::class)->where('creditPayoutOrderId', $id)->name('creditPayouts.confirm');
});
