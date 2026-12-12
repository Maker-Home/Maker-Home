<?php

/*
 * The admin's payments (docs/design.md PAY-5, PAY-10, PAY-16, PAY-24, W-15, W-123): the list and one
 * payment; a refund in its two steps, the order and its confirmation, and one settled by hand; money
 * given back outside the system; the credit of a payment that could not be applied kept for its payer;
 * the payment company's id for the charge of a payment the import brought;
 * a charge, read and settled by hand; and the charges and the refunds stuck at the payment company.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\Payments\ConfirmRefundOrder;
use App\Http\Controllers\Admin\Money\Payments\ListPayments;
use App\Http\Controllers\Admin\Money\Payments\ListStuckCharges;
use App\Http\Controllers\Admin\Money\Payments\ListStuckRefunds;
use App\Http\Controllers\Admin\Money\Payments\OrderRefund;
use App\Http\Controllers\Admin\Money\Payments\RecordExternalRefund;
use App\Http\Controllers\Admin\Money\Payments\ReleaseCredit;
use App\Http\Controllers\Admin\Money\Payments\SetProviderReference;
use App\Http\Controllers\Admin\Money\Payments\SettleCharge;
use App\Http\Controllers\Admin\Money\Payments\SettleRefund;
use App\Http\Controllers\Admin\Money\Payments\ShowCharge;
use App\Http\Controllers\Admin\Money\Payments\ShowExternalRefundForm;
use App\Http\Controllers\Admin\Money\Payments\ShowPayment;
use App\Http\Controllers\Admin\Money\Payments\ShowProviderReferenceForm;
use App\Http\Controllers\Admin\Money\Payments\ShowRefundForm;
use App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder;
use App\Http\Controllers\Admin\Money\Payments\ShowSettleCharge;
use App\Http\Controllers\Admin\Money\Payments\ShowSettleRefund;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/payments', ListPayments::class)->name('payments.index');
    Route::get('/payments/{paymentId}', ShowPayment::class)->where('paymentId', $id)->name('payments.show');
    Route::get('/payments/{paymentId}/refund', ShowRefundForm::class)->where('paymentId', $id)->name('payments.refund');
    Route::post('/payments/{paymentId}/refundOrders', OrderRefund::class)->where('paymentId', $id)->name('payments.orderRefund');
    Route::get('/payments/{paymentId}/externalRefund', ShowExternalRefundForm::class)->where('paymentId', $id)->name('payments.externalRefund');
    Route::post('/payments/{paymentId}/externalRefunds', RecordExternalRefund::class)->where('paymentId', $id)->name('payments.recordExternalRefund');
    Route::post('/payments/{paymentId}/creditRelease', ReleaseCredit::class)->where('paymentId', $id)->name('payments.release');
    Route::get('/payments/{paymentId}/providerReference', ShowProviderReferenceForm::class)->where('paymentId', $id)->name('payments.providerReferenceForm');
    Route::post('/payments/{paymentId}/providerReference', SetProviderReference::class)->where('paymentId', $id)->name('payments.providerReference');
    Route::get('/refundOrders/stuck', ListStuckRefunds::class)->name('refundOrders.stuck');
    Route::get('/refundOrders/{refundOrderId}', ShowRefundOrder::class)->where('refundOrderId', $id)->name('refundOrders.show');
    Route::post('/refundOrders/{refundOrderId}/confirmation', ConfirmRefundOrder::class)->where('refundOrderId', $id)->name('refundOrders.confirm');
    Route::get('/refundOrders/{refundOrderId}/settle', ShowSettleRefund::class)->where('refundOrderId', $id)->name('refundOrders.settle');
    Route::post('/refundOrders/{refundOrderId}/handSettlement', SettleRefund::class)->where('refundOrderId', $id)->name('refundOrders.handSettlement');
    Route::get('/charges/stuck', ListStuckCharges::class)->name('charges.stuck');
    Route::get('/charges/{chargeId}', ShowCharge::class)->where('chargeId', $id)->name('charges.show');
    Route::get('/charges/{chargeId}/settle', ShowSettleCharge::class)->where('chargeId', $id)->name('charges.settle');
    Route::post('/charges/{chargeId}/handSettlement', SettleCharge::class)->where('chargeId', $id)->name('charges.handSettlement');
});
