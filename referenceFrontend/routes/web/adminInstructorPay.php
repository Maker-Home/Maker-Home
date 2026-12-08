<?php

/*
 * The treasurer's page of instructor pay (docs/design.md INS-4, INS-5): its Waiting tab, a
 * line's Approve, and Change amount, a form of its own that the tab opens in a modal, with its save; its
 * Approved tab, with Record payment, a form of its own that a card opens in a modal, and its save; and its
 * Paid tab, with a payment's own page and Void, a form of its own, each opened in a modal (INS-6). A
 * reimbursement request's Approve and Decline, from the Waiting tab, and Void, from the Approved tab, are each a
 * form of its own opened in a modal, with its save (INS-10, INS-11).
 * App\Providers\AdminInstructorPayServiceProvider adds the page to the menu. Each is behind the sign-in
 * door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\InstructorPay\ApproveEarning;
use App\Http\Controllers\Admin\InstructorPay\ApproveReimbursement;
use App\Http\Controllers\Admin\InstructorPay\ChangeEarningAmount;
use App\Http\Controllers\Admin\InstructorPay\DeclineReimbursement;
use App\Http\Controllers\Admin\InstructorPay\RecordInstructorPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowApprovedEarnings;
use App\Http\Controllers\Admin\InstructorPay\ShowChangeEarningAmount;
use App\Http\Controllers\Admin\InstructorPay\ShowInstructorPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowInstructorPayments;
use App\Http\Controllers\Admin\InstructorPay\ShowRecordInstructorPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowReimbursementAnswer;
use App\Http\Controllers\Admin\InstructorPay\ShowVoidInstructorPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowWaitingEarnings;
use App\Http\Controllers\Admin\InstructorPay\VoidInstructorPayment;
use App\Http\Controllers\Admin\InstructorPay\VoidReimbursement;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/instructorPay', ShowWaitingEarnings::class)->name('instructorPay.index');
    Route::put('/instructorPay/earnings/{instructorEarningId}/approval', ApproveEarning::class)->where('instructorEarningId', $id)->name('instructorPay.approve');
    Route::get('/instructorPay/classes/{eventId}/earnings/{instructorEarningId}/amount', ShowChangeEarningAmount::class)->where(['eventId' => $id, 'instructorEarningId' => $id])->name('instructorPay.amount');
    Route::post('/instructorPay/classes/{eventId}/earnings/{instructorEarningId}/corrections', ChangeEarningAmount::class)->where(['eventId' => $id, 'instructorEarningId' => $id])->name('instructorPay.corrections');
    Route::get('/instructorPay/approved', ShowApprovedEarnings::class)->name('instructorPay.approved');
    Route::get('/instructorPay/instructors/{personId}/payment', ShowRecordInstructorPayment::class)->where('personId', $id)->name('instructorPay.payment');
    Route::post('/instructorPay/instructors/{personId}/payments', RecordInstructorPayment::class)->where('personId', $id)->name('instructorPay.record');
    Route::get('/instructorPay/paid', ShowInstructorPayments::class)->name('instructorPay.paid');
    Route::get('/instructorPay/payments/{instructorPaymentId}', ShowInstructorPayment::class)->where('instructorPaymentId', $id)->name('instructorPay.payments.show');
    Route::get('/instructorPay/payments/{instructorPaymentId}/void', ShowVoidInstructorPayment::class)->where('instructorPaymentId', $id)->name('instructorPay.payments.voidForm');
    Route::post('/instructorPay/payments/{instructorPaymentId}/void', VoidInstructorPayment::class)->where('instructorPaymentId', $id)->name('instructorPay.payments.void');
    foreach (['approve' => ApproveReimbursement::class, 'decline' => DeclineReimbursement::class, 'void' => VoidReimbursement::class] as $answer => $send) {
        Route::get('/instructorPay/reimbursements/{reimbursementRequestId}/'.$answer, ShowReimbursementAnswer::class)->where('reimbursementRequestId', $id)->defaults('answer', $answer)->name('instructorPay.reimbursements.'.$answer.'Form');
        Route::post('/instructorPay/reimbursements/{reimbursementRequestId}/'.$answer, $send)->where('reimbursementRequestId', $id)->name('instructorPay.reimbursements.'.$answer);
    }
});
