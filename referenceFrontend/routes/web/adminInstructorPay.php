<?php

/*
 * How the instructors of a course or a class are paid, on the admins' pages of them (docs/design.md INS-3):
 * the Instructor pay form of a course and of a class, each a page of its own that the course's or the
 * class's page opens in a modal, its save, and Use the course's, which a class's page sends from a box that
 * asks first. The treasurer's page of instructor pay (docs/design.md INS-4, INS-5): its Waiting tab, a
 * line's Approve, and Change amount, a form of its own that the tab opens in a modal, with its save.
 * App\Providers\AdminInstructorPayServiceProvider adds the page to the menu. Each is behind the sign-in
 * door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\InstructorPay\ApproveEarning;
use App\Http\Controllers\Admin\InstructorPay\ChangeEarningAmount;
use App\Http\Controllers\Admin\InstructorPay\ClearEventPayArrangement;
use App\Http\Controllers\Admin\InstructorPay\SetCoursePayArrangement;
use App\Http\Controllers\Admin\InstructorPay\SetEventPayArrangement;
use App\Http\Controllers\Admin\InstructorPay\ShowChangeEarningAmount;
use App\Http\Controllers\Admin\InstructorPay\ShowCoursePayArrangement;
use App\Http\Controllers\Admin\InstructorPay\ShowEventPayArrangement;
use App\Http\Controllers\Admin\InstructorPay\ShowWaitingEarnings;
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
});
