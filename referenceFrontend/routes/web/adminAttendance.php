<?php

/*
 * Taking a session's attendance on the admin's side (docs/design.md EVT-9, EVT-10): the roster, a person's
 * sheet that More on their row opens, each mark with its Undo, the form that names the certifications a person earned, the page of a person's
 * code to sign that Show code opens, with New code, which comes back to it, and Close of its code (AGR-6), and Submit attendance, each other mark coming
 * back to the roster; the messages about a person's registration, with whom each went to, and
 * Send (EVT-46); and the form that corrects when an instructor started and stopped the class (INS-2). The session's page leads here. Every route passes the
 * sign-in door, and the API says who may. A person's photo, drawn large, is the page a tap on their row's photo opens.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Sessions\AttendanceMarks;
use App\Http\Controllers\Admin\Sessions\CorrectTimeEntry;
use App\Http\Controllers\Admin\Sessions\SendAttendanceMessage;
use App\Http\Controllers\Admin\Sessions\ShowAttendance;
use App\Http\Controllers\Admin\Sessions\ShowAttendanceCompletion;
use App\Http\Controllers\Admin\Sessions\ShowAttendanceMessages;
use App\Http\Controllers\Admin\Sessions\ShowAttendanceNotCompleted;
use App\Http\Controllers\Admin\Sessions\ShowAttendancePerson;
use App\Http\Controllers\Admin\Sessions\ShowAttendancePhoto;
use App\Http\Controllers\Admin\Sessions\ShowAttendanceSigningCode;
use App\Http\Controllers\Admin\Sessions\ShowCorrectTimeEntry;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;
$session = ['sessionId' => $id];
$registration = [...$session, 'registrationId' => $id];
$checkIn = [...$registration, 'checkInId' => $id];
$person = '/registrations/{registrationId}';
$timeEntry = [...$session, 'personId' => $id];

Route::prefix('admin/sessions/{sessionId}/attendance')->middleware(RequireSignIn::ALIAS)->name('admin.sessions.attendance')->group(function () use ($session, $registration, $checkIn, $person, $timeEntry): void {
    Route::get('/', ShowAttendance::class)->where($session);
    Route::get($person, ShowAttendancePerson::class)->where($registration)->name('.person');
    Route::get($person.'/photo', ShowAttendancePhoto::class)->where($registration)->name('.photo');
    Route::post($person.'/check-in', [AttendanceMarks::class, 'checkIn'])->where($registration)->name('.checkIn');
    Route::patch($person.'/check-ins/{checkInId}', [AttendanceMarks::class, 'changeCheckIn'])->where($checkIn)->name('.checkIns');
    Route::delete($person.'/check-ins/{checkInId}', [AttendanceMarks::class, 'removeCheckIn'])->where($checkIn)->name('.checkIns.remove');
    Route::post($person.'/check-ins/{checkInId}/signature-requests', [AttendanceMarks::class, 'requestSignature'])->where($checkIn)->name('.signatureRequests');
    Route::get($person.'/signing-code', ShowAttendanceSigningCode::class)->where($registration)->name('.signingCode');
    Route::delete('/signing-code', [AttendanceMarks::class, 'closeSigningCode'])->where($session)->name('.signingCode.close');
    Route::put($person.'/no-show', [AttendanceMarks::class, 'markNoShow'])->where($registration)->name('.noShow');
    Route::delete($person.'/no-show', [AttendanceMarks::class, 'clearNoShow'])->where($registration)->name('.noShow.clear');
    Route::get($person.'/completion', ShowAttendanceCompletion::class)->where($registration)->name('.completion.show');
    Route::put($person.'/completion', [AttendanceMarks::class, 'complete'])->where($registration)->name('.completion');
    Route::delete($person.'/completion', [AttendanceMarks::class, 'clearCompletion'])->where($registration)->name('.completion.clear');
    Route::get($person.'/did-not-complete', ShowAttendanceNotCompleted::class)->where($registration)->name('.notCompleted.show');
    Route::put($person.'/did-not-complete', [AttendanceMarks::class, 'notComplete'])->where($registration)->name('.notCompleted');
    Route::get($person.'/messages', ShowAttendanceMessages::class)->where($registration)->name('.messages');
    Route::post($person.'/messages', SendAttendanceMessage::class)->where($registration)->name('.messages.send');
    Route::post('/attendance-submission', [AttendanceMarks::class, 'submit'])->where($session)->name('.submit');
    Route::get('/time-entries/{personId}', ShowCorrectTimeEntry::class)->where($timeEntry)->name('.timeEntry');
    Route::put('/time-entries/{personId}', CorrectTimeEntry::class)->where($timeEntry)->name('.timeEntry.correct');
});
