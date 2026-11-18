<?php

/*
 * Taking an event's attendance on the admin's side (docs/design.md EVT-9, EVT-10): the roster at one
 * meeting, the photo of a person on it, each mark with its Undo, the form that names the certifications a person earned, and Submit attendance, each mark coming
 * back to the roster at the meeting it was made at. The event's page leads here. Every route passes the
 * sign-in door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Events\AttendanceMarks;
use App\Http\Controllers\Admin\Events\ShowAttendance;
use App\Http\Controllers\Admin\Events\ShowAttendanceCompletion;
use App\Http\Controllers\Portal\Teaching\ShowRosterPhoto;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';
$event = ['eventId' => $id];
$meeting = [...$event, 'meetingId' => $id];
$registration = [...$meeting, 'eventRegistrationId' => $id];
$checkIn = [...$registration, 'eventCheckInId' => $id];
$person = '/meetings/{meetingId}/registrations/{eventRegistrationId}';

Route::prefix('admin/events/{eventId}/attendance')->middleware(RequireSignIn::ALIAS)->name('admin.events.attendance')->group(function () use ($event, $meeting, $registration, $checkIn, $person, $id): void {
    Route::get('/', ShowAttendance::class)->where($event);
    Route::get('/meetings/{meetingId}', ShowAttendance::class)->where($meeting)->name('.meeting');
    Route::get('/registrations/{eventRegistrationId}/photo', ShowRosterPhoto::class)->where([...$event, 'eventRegistrationId' => $id])->name('.photo');
    Route::post($person.'/checkIn', [AttendanceMarks::class, 'checkIn'])->where($registration)->name('.checkIn');
    Route::patch($person.'/checkIns/{eventCheckInId}', [AttendanceMarks::class, 'changeCheckIn'])->where($checkIn)->name('.checkIns');
    Route::delete($person.'/checkIns/{eventCheckInId}', [AttendanceMarks::class, 'removeCheckIn'])->where($checkIn)->name('.checkIns.remove');
    Route::put($person.'/noShow', [AttendanceMarks::class, 'markNoShow'])->where($registration)->name('.noShow');
    Route::delete($person.'/noShow', [AttendanceMarks::class, 'clearNoShow'])->where($registration)->name('.noShow.clear');
    Route::get($person.'/completion', ShowAttendanceCompletion::class)->where($registration)->name('.completion.show');
    Route::put($person.'/completion', [AttendanceMarks::class, 'complete'])->where($registration)->name('.completion');
    Route::delete($person.'/completion', [AttendanceMarks::class, 'clearCompletion'])->where($registration)->name('.completion.clear');
    Route::post('/meetings/{meetingId}/attendanceSubmission', [AttendanceMarks::class, 'submit'])->where($meeting)->name('.submit');
});
