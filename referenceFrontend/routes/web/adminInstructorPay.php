<?php

/*
 * The treasurer's page of instructor pay (docs/design.md INS-4, INS-5): its Waiting tab, a
 * line's Approve, and Change amount, a form of its own that the tab opens in a modal, with its save; its
 * Approved tab, with Record payment, a form of its own that a card opens in a modal, and its save; and its
 * Paid tab, with a payment's own page and Void, a form of its own, each opened in a modal (INS-6). A
 * reimbursement request's Approve and Decline, from the Waiting tab, and Void, from the Approved tab, open the
 * forms of the page Reimbursements (routes/web/adminReimbursements.php, PAY-76, PAY-77).
 * App\Providers\AdminInstructorPayServiceProvider adds the page to the menu. Each is behind the sign-in
 * door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\InstructorPay\ApproveEarning;
use App\Http\Controllers\Admin\InstructorPay\ChangeEarningAmount;
use App\Http\Controllers\Admin\InstructorPay\RecordPersonPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowApprovedEarnings;
use App\Http\Controllers\Admin\InstructorPay\ShowChangeEarningAmount;
use App\Http\Controllers\Admin\InstructorPay\ShowPersonPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowPersonPayments;
use App\Http\Controllers\Admin\InstructorPay\ShowRecordPersonPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowVoidPersonPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowWaitingEarnings;
use App\Http\Controllers\Admin\InstructorPay\VoidPersonPayment;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/instructorPay', ShowWaitingEarnings::class)->name('instructorPay.index');
    Route::put('/instructorPay/earnings/{personEarningId}/approval', ApproveEarning::class)->where('personEarningId', $id)->name('instructorPay.approve');
    Route::get('/instructorPay/sessions/{sessionId}/earnings/{personEarningId}/amount', ShowChangeEarningAmount::class)->where(['sessionId' => $id, 'personEarningId' => $id])->name('instructorPay.amount');
    Route::post('/instructorPay/sessions/{sessionId}/earnings/{personEarningId}/corrections', ChangeEarningAmount::class)->where(['sessionId' => $id, 'personEarningId' => $id])->name('instructorPay.corrections');
    Route::get('/instructorPay/approved', ShowApprovedEarnings::class)->name('instructorPay.approved');
    Route::get('/instructorPay/instructors/{personId}/payment', ShowRecordPersonPayment::class)->where('personId', $id)->name('instructorPay.payment');
    Route::post('/instructorPay/instructors/{personId}/payments', RecordPersonPayment::class)->where('personId', $id)->name('instructorPay.record');
    Route::get('/instructorPay/paid', ShowPersonPayments::class)->name('instructorPay.paid');
    Route::get('/instructorPay/payments/{personPaymentId}', ShowPersonPayment::class)->where('personPaymentId', $id)->name('instructorPay.payments.show');
    Route::get('/instructorPay/payments/{personPaymentId}/void', ShowVoidPersonPayment::class)->where('personPaymentId', $id)->name('instructorPay.payments.voidForm');
    Route::post('/instructorPay/payments/{personPaymentId}/void', VoidPersonPayment::class)->where('personPaymentId', $id)->name('instructorPay.payments.void');
});
