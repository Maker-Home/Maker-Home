<?php

/*
 * How the instructors of a course or a class are paid, on the admins' pages of them (docs/design.md INS-3):
 * the Instructor pay form of a course and of a class, each a page of its own that the course's or the
 * class's page opens in a modal, its save, and Use the course's, which a class's page sends from a box that
 * asks first. The treasurer's page of instructor pay (docs/design.md INS-4, INS-5): its Waiting tab, a
 * line's Approve, and Change amount, a form of its own that the tab opens in a modal, with its save; its
 * Approved tab, with Record payment, a form of its own that a card opens in a modal, and its save; and its
 * Paid tab, with a payment's own page and Void, a form of its own, each opened in a modal (INS-6); and its
 * Questions tab, with Answer, a form of its own that a row opens in a modal, and its send (INS-7).
 * App\Providers\AdminInstructorPayServiceProvider adds the page to the menu. Each is behind the sign-in
 * door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\InstructorPay\AnswerQuestion;
use App\Http\Controllers\Admin\InstructorPay\ApproveEarning;
use App\Http\Controllers\Admin\InstructorPay\ChangeEarningAmount;
use App\Http\Controllers\Admin\InstructorPay\ClearEventPayArrangement;
use App\Http\Controllers\Admin\InstructorPay\RecordInstructorPayment;
use App\Http\Controllers\Admin\InstructorPay\SetCoursePayArrangement;
use App\Http\Controllers\Admin\InstructorPay\SetEventPayArrangement;
use App\Http\Controllers\Admin\InstructorPay\ShowAnswerQuestion;
use App\Http\Controllers\Admin\InstructorPay\ShowApprovedEarnings;
use App\Http\Controllers\Admin\InstructorPay\ShowChangeEarningAmount;
use App\Http\Controllers\Admin\InstructorPay\ShowCoursePayArrangement;
use App\Http\Controllers\Admin\InstructorPay\ShowEventPayArrangement;
use App\Http\Controllers\Admin\InstructorPay\ShowInstructorPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowInstructorPayments;
use App\Http\Controllers\Admin\InstructorPay\ShowQuestionedEarnings;
use App\Http\Controllers\Admin\InstructorPay\ShowRecordInstructorPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowVoidInstructorPayment;
use App\Http\Controllers\Admin\InstructorPay\ShowWaitingEarnings;
use App\Http\Controllers\Admin\InstructorPay\VoidInstructorPayment;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/courses/{courseId}/payArrangement', ShowCoursePayArrangement::class)->where('courseId', $id)->name('courses.payArrangement.edit');
    Route::put('/courses/{courseId}/payArrangement', SetCoursePayArrangement::class)->where('courseId', $id)->name('courses.payArrangement.set');
    Route::get('/events/{eventId}/payArrangement', ShowEventPayArrangement::class)->where('eventId', $id)->name('events.payArrangement.edit');
    Route::put('/events/{eventId}/payArrangement', SetEventPayArrangement::class)->where('eventId', $id)->name('events.payArrangement.set');
    Route::delete('/events/{eventId}/payArrangement', ClearEventPayArrangement::class)->where('eventId', $id)->name('events.payArrangement.clear');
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
    Route::get('/instructorPay/questions', ShowQuestionedEarnings::class)->name('instructorPay.questions');
    Route::get('/instructorPay/classes/{eventId}/earnings/{instructorEarningId}/answer', ShowAnswerQuestion::class)->where(['eventId' => $id, 'instructorEarningId' => $id])->name('instructorPay.answerForm');
    Route::put('/instructorPay/classes/{eventId}/earnings/{instructorEarningId}/answer', AnswerQuestion::class)->where(['eventId' => $id, 'instructorEarningId' => $id])->name('instructorPay.answer');
});
