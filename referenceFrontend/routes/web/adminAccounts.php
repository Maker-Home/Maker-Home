<?php

/*
 * A person's account on the admin's money screens (docs/design.md PAY-5, PAY-41): what they owe and have
 * in credit, and their credit paid out in two steps, the order and its confirmation.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\Accounts\ConfirmPayout;
use App\Http\Controllers\Admin\Money\Accounts\OrderPayout;
use App\Http\Controllers\Admin\Money\Accounts\ShowAccount;
use App\Http\Controllers\Admin\Money\Accounts\ShowOrderPayout;
use App\Http\Controllers\Admin\Money\Accounts\ShowPayoutOrder;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/people/{personId}/account', ShowAccount::class)->where('personId', $id)->name('accounts.show');
    Route::get('/people/{personId}/creditPayouts/new', ShowOrderPayout::class)->where('personId', $id)->name('accounts.payout');
    Route::post('/people/{personId}/creditPayouts', OrderPayout::class)->where('personId', $id)->name('accounts.orderPayout');
    Route::get('/creditPayouts/{creditPayoutOrderId}', ShowPayoutOrder::class)->where('creditPayoutOrderId', $id)->name('creditPayouts.show');
    Route::post('/creditPayouts/{creditPayoutOrderId}/confirmation', ConfirmPayout::class)->where('creditPayoutOrderId', $id)->name('creditPayouts.confirm');
});
