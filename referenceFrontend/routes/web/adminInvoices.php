<?php

/*
 * The admin's invoices (docs/design.md PAY-5, PAY-12, PAY-19, ADM-1, W-15): the list and one invoice,
 * which steps through the list it was opened from; an invoice raised by hand for a person, then charged
 * to their saved card as a step of its own; a line adjusted; and a payment made outside recorded.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\Invoices\AdjustInvoice;
use App\Http\Controllers\Admin\Money\Invoices\ChargeInvoice;
use App\Http\Controllers\Admin\Money\Invoices\ListInvoices;
use App\Http\Controllers\Admin\Money\Invoices\RaiseInvoice;
use App\Http\Controllers\Admin\Money\Invoices\RecordExternalPayment;
use App\Http\Controllers\Admin\Money\Invoices\ShowAdjustInvoice;
use App\Http\Controllers\Admin\Money\Invoices\ShowInvoice;
use App\Http\Controllers\Admin\Money\Invoices\ShowRaiseInvoice;
use App\Http\Controllers\Admin\Money\Invoices\ShowRecordPayment;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/invoices', ListInvoices::class)->name('invoices.index');
    Route::get('/invoices/{invoiceId}', ShowInvoice::class)->where('invoiceId', $id)->name('invoices.show');
    Route::post('/invoices/{invoiceId}/charge', ChargeInvoice::class)->where('invoiceId', $id)->name('invoices.charge');
    Route::get('/invoices/{invoiceId}/payment', ShowRecordPayment::class)->where('invoiceId', $id)->name('invoices.payment');
    Route::post('/invoices/{invoiceId}/external-payments', RecordExternalPayment::class)->where('invoiceId', $id)->name('invoices.recordPayment');
    Route::get('/invoices/{invoiceId}/lines/{lineId}/adjust', ShowAdjustInvoice::class)->where(['invoiceId' => $id, 'lineId' => $id])->name('invoices.adjust');
    Route::post('/invoices/{invoiceId}/lines/{lineId}/adjustments', AdjustInvoice::class)->where(['invoiceId' => $id, 'lineId' => $id])->name('invoices.adjustments');
    Route::get('/people/{personId}/invoices/new', ShowRaiseInvoice::class)->where('personId', $id)->name('invoices.create');
    Route::post('/people/{personId}/invoices', RaiseInvoice::class)->where('personId', $id)->name('invoices.raise');
});
