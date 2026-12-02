<?php

/*
 * Taking an event's attendance on the admin's side (docs/design.md EVT-9, EVT-10): the roster at one
 * meeting, the photo of a person on it, a person's sheet that More on their row opens, each mark with its Undo, the form that names the certifications a person earned, a signature request for a person waiting to sign and Close of its code (AGR-6), and Submit attendance, each mark coming
 * back to the roster at the meeting it was made at, at the address of the roster it was pressed on
 * (App\Http\Middleware\BackToRoster); the messages about a person's registration, with whom each went to, and
 * Send (EVT-46); and the form that corrects when an instructor started and stopped a meeting (INS-2). The event's page leads here. Every route passes the
 * sign-in door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Events\AttendanceMarks;
use App\Http\Controllers\Admin\Events\CorrectTimeEntry;
use App\Http\Controllers\Admin\Events\SendAttendanceMessage;
use App\Http\Controllers\Admin\Events\ShowAttendance;
use App\Http\Controllers\Admin\Events\ShowAttendanceCompletion;
use App\Http\Controllers\Admin\Events\ShowAttendanceMessages;
use App\Http\Controllers\Admin\Events\ShowAttendanceNotCompleted;
use App\Http\Controllers\Admin\Events\ShowAttendancePerson;
use App\Http\Controllers\Admin\Events\ShowCorrectTimeEntry;
use App\Http\Controllers\Portal\Teaching\ShowRosterPhoto;
use App\Http\Middleware\BackToRoster;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';
$event = ['eventId' => $id];
$meeting = [...$event, 'meetingId' => $id];
$registration = [...$meeting, 'eventRegistrationId' => $id];
$checkIn = [...$registration, 'eventCheckInId' => $id];
$person = '/meetings/{meetingId}/registrations/{eventRegistrationId}';
$timeEntry = [...$meeting, 'personId' => $id];

Route::prefix('admin/events/{eventId}/attendance')->middleware([RequireSignIn::ALIAS, BackToRoster::class.':admin.events.attendance'])->name('admin.events.attendance')->group(function () use ($event, $meeting, $registration, $checkIn, $person, $timeEntry, $id): void {
    Route::get('/', ShowAttendance::class)->where($event);
    Route::get('/meetings/{meetingId}', ShowAttendance::class)->where($meeting)->name('.meeting');
    Route::get('/registrations/{eventRegistrationId}/photo', ShowRosterPhoto::class)->where([...$event, 'eventRegistrationId' => $id])->name('.photo');
    Route::get($person, ShowAttendancePerson::class)->where($registration)->name('.person');
    Route::post($person.'/checkIn', [AttendanceMarks::class, 'checkIn'])->where($registration)->name('.checkIn');
    Route::patch($person.'/checkIns/{eventCheckInId}', [AttendanceMarks::class, 'changeCheckIn'])->where($checkIn)->name('.checkIns');
    Route::delete($person.'/checkIns/{eventCheckInId}', [AttendanceMarks::class, 'removeCheckIn'])->where($checkIn)->name('.checkIns.remove');
    Route::post($person.'/checkIns/{eventCheckInId}/signatureRequests', [AttendanceMarks::class, 'requestSignature'])->where($checkIn)->name('.signatureRequests');
    Route::delete('/meetings/{meetingId}/signingCode', [AttendanceMarks::class, 'closeSigningCode'])->where($meeting)->name('.signingCode.close');
    Route::put($person.'/noShow', [AttendanceMarks::class, 'markNoShow'])->where($registration)->name('.noShow');
    Route::delete($person.'/noShow', [AttendanceMarks::class, 'clearNoShow'])->where($registration)->name('.noShow.clear');
    Route::get($person.'/completion', ShowAttendanceCompletion::class)->where($registration)->name('.completion.show');
    Route::put($person.'/completion', [AttendanceMarks::class, 'complete'])->where($registration)->name('.completion');
    Route::delete($person.'/completion', [AttendanceMarks::class, 'clearCompletion'])->where($registration)->name('.completion.clear');
    Route::get($person.'/didNotComplete', ShowAttendanceNotCompleted::class)->where($registration)->name('.notCompleted.show');
    Route::put($person.'/didNotComplete', [AttendanceMarks::class, 'notComplete'])->where($registration)->name('.notCompleted');
    Route::get($person.'/messages', ShowAttendanceMessages::class)->where($registration)->name('.messages');
    Route::post($person.'/messages', SendAttendanceMessage::class)->where($registration)->name('.messages.send');
    Route::post('/meetings/{meetingId}/attendanceSubmission', [AttendanceMarks::class, 'submit'])->where($meeting)->name('.submit');
    Route::get('/meetings/{meetingId}/timeEntries/{personId}', ShowCorrectTimeEntry::class)->where($timeEntry)->name('.timeEntry');
    Route::put('/meetings/{meetingId}/timeEntries/{personId}', CorrectTimeEntry::class)->where($timeEntry)->name('.timeEntry.correct');
});
