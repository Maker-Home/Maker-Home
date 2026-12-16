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
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/payments', ListPayments::class)->name('payments.index');
    Route::get('/payments/{paymentId}', ShowPayment::class)->where('paymentId', $id)->name('payments.show');
    Route::get('/payments/{paymentId}/refund', ShowRefundForm::class)->where('paymentId', $id)->name('payments.refund');
    Route::post('/payments/{paymentId}/refund-orders', OrderRefund::class)->where('paymentId', $id)->name('payments.orderRefund');
    Route::get('/payments/{paymentId}/external-refund', ShowExternalRefundForm::class)->where('paymentId', $id)->name('payments.externalRefund');
    Route::post('/payments/{paymentId}/external-refunds', RecordExternalRefund::class)->where('paymentId', $id)->name('payments.recordExternalRefund');
    Route::post('/payments/{paymentId}/credit-release', ReleaseCredit::class)->where('paymentId', $id)->name('payments.release');
    Route::get('/payments/{paymentId}/provider-reference', ShowProviderReferenceForm::class)->where('paymentId', $id)->name('payments.providerReferenceForm');
    Route::post('/payments/{paymentId}/provider-reference', SetProviderReference::class)->where('paymentId', $id)->name('payments.providerReference');
    Route::get('/refund-orders/stuck', ListStuckRefunds::class)->name('refundOrders.stuck');
    Route::get('/refund-orders/{refundOrderId}', ShowRefundOrder::class)->where('refundOrderId', $id)->name('refundOrders.show');
    Route::post('/refund-orders/{refundOrderId}/confirmation', ConfirmRefundOrder::class)->where('refundOrderId', $id)->name('refundOrders.confirm');
    Route::get('/refund-orders/{refundOrderId}/settle', ShowSettleRefund::class)->where('refundOrderId', $id)->name('refundOrders.settle');
    Route::post('/refund-orders/{refundOrderId}/hand-settlement', SettleRefund::class)->where('refundOrderId', $id)->name('refundOrders.handSettlement');
    Route::get('/charges/stuck', ListStuckCharges::class)->name('charges.stuck');
    Route::get('/charges/{chargeId}', ShowCharge::class)->where('chargeId', $id)->name('charges.show');
    Route::get('/charges/{chargeId}/settle', ShowSettleCharge::class)->where('chargeId', $id)->name('charges.settle');
    Route::post('/charges/{chargeId}/hand-settlement', SettleCharge::class)->where('chargeId', $id)->name('charges.handSettlement');
});
