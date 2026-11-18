<?php

/*
 * Teaching, on the member's side (docs/design.md POR-12, EVT-9, EVT-10, EVT-11): the list of the classes a
 * person teaches, a class's roster at one meeting, the photo of a person on it, each mark of the roster
 * with its Undo, the form that names the certifications a person earned, Check ID and Photo, each a form of its own, a code scanned, Add a walk-in and
 * Close of its code (EVT-40), Start class, and Submit attendance. Each mark and each press comes back to the roster at the meeting it was made at.
 * Schedule a class is its form and the press that sends it, which lands on the new class's roster.
 * Ask to move and Ask to cancel are each a form, which one press sends, and Withdraw takes back a request
 * still waiting; each lands on the class's roster.
 * Every route passes the sign-in door. App\Providers\PortalTeachingServiceProvider adds the list to the
 * member's menu and the card to their home.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Teaching\AddWalkIn;
use App\Http\Controllers\Portal\Teaching\ChangeCheckIn;
use App\Http\Controllers\Portal\Teaching\CheckIn;
use App\Http\Controllers\Portal\Teaching\ClearCompleted;
use App\Http\Controllers\Portal\Teaching\ClearNoShow;
use App\Http\Controllers\Portal\Teaching\CloseWalkInCode;
use App\Http\Controllers\Portal\Teaching\EndClass;
use App\Http\Controllers\Portal\Teaching\IdentityCheckMarks;
use App\Http\Controllers\Portal\Teaching\MarkCompleted;
use App\Http\Controllers\Portal\Teaching\MarkNoShow;
use App\Http\Controllers\Portal\Teaching\RemoveCheckIn;
use App\Http\Controllers\Portal\Teaching\RequestChange;
use App\Http\Controllers\Portal\Teaching\ScanCode;
use App\Http\Controllers\Portal\Teaching\ScheduleClass;
use App\Http\Controllers\Portal\Teaching\ShowAskToCancel;
use App\Http\Controllers\Portal\Teaching\ShowAskToMove;
use App\Http\Controllers\Portal\Teaching\ShowIdentityCheck;
use App\Http\Controllers\Portal\Teaching\ShowMarkCompleted;
use App\Http\Controllers\Portal\Teaching\ShowRosterPhoto;
use App\Http\Controllers\Portal\Teaching\ShowScheduleClass;
use App\Http\Controllers\Portal\Teaching\ShowTeaching;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Controllers\Portal\Teaching\StartClass;
use App\Http\Controllers\Portal\Teaching\SubmitAttendance;
use App\Http\Controllers\Portal\Teaching\WithdrawChangeRequest;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';
$event = ['eventId' => $id];
$meeting = [...$event, 'meetingId' => $id];
$registration = [...$meeting, 'eventRegistrationId' => $id];
$checkIn = [...$registration, 'eventCheckInId' => $id];
$person = '/{eventId}/meetings/{meetingId}/registrations/{eventRegistrationId}';

Route::prefix('portal/teaching')->middleware(RequireSignIn::ALIAS)->name('portal.teaching')->group(function () use ($event, $meeting, $registration, $checkIn, $person, $id): void {
    Route::get('/', ShowTeaching::class);
    Route::get('/schedule', ShowScheduleClass::class)->name('.schedule');
    Route::post('/schedule', ScheduleClass::class)->name('.schedule.send');
    Route::get('/{eventId}', ShowTeachingCard::class)->where($event)->name('.class');
    Route::get('/{eventId}/meetings/{meetingId}', ShowTeachingCard::class)->where($meeting)->name('.meeting');
    Route::get('/{eventId}/registrations/{eventRegistrationId}/photo', ShowRosterPhoto::class)->where([...$event, 'eventRegistrationId' => $id])->name('.photo');
    Route::post($person.'/checkIn', CheckIn::class)->where($registration)->name('.checkIn');
    Route::patch($person.'/checkIns/{eventCheckInId}', ChangeCheckIn::class)->where($checkIn)->name('.checkIns');
    Route::delete($person.'/checkIns/{eventCheckInId}', RemoveCheckIn::class)->where($checkIn)->name('.checkIns.remove');
    Route::put($person.'/noShow', MarkNoShow::class)->where($registration)->name('.noShow');
    Route::delete($person.'/noShow', ClearNoShow::class)->where($registration)->name('.noShow.clear');
    Route::get($person.'/completion', ShowMarkCompleted::class)->where($registration)->name('.completion.show');
    Route::put($person.'/completion', MarkCompleted::class)->where($registration)->name('.completion');
    Route::delete($person.'/completion', ClearCompleted::class)->where($registration)->name('.completion.clear');
    Route::get($person.'/identityCheck', [ShowIdentityCheck::class, 'check'])->where($registration)->name('.identityCheck.show');
    Route::post($person.'/identityCheck', [IdentityCheckMarks::class, 'check'])->where($registration)->name('.identityCheck');
    Route::get($person.'/orientationPhoto', [ShowIdentityCheck::class, 'photo'])->where($registration)->name('.orientationPhoto.show');
    Route::put($person.'/orientationPhoto', [IdentityCheckMarks::class, 'photo'])->where($registration)->name('.orientationPhoto');
    Route::post('/{eventId}/meetings/{meetingId}/scan', ScanCode::class)->where($meeting)->name('.scan');
    Route::post('/{eventId}/meetings/{meetingId}/walkInCodes', AddWalkIn::class)->where($meeting)->name('.walkInCodes');
    Route::delete('/{eventId}/meetings/{meetingId}/walkInCode', CloseWalkInCode::class)->where($meeting)->name('.walkInCode.close');
    Route::put('/{eventId}/meetings/{meetingId}/start', StartClass::class)->where($meeting)->name('.start');
    Route::put('/{eventId}/meetings/{meetingId}/end', EndClass::class)->where($meeting)->name('.end');
    Route::post('/{eventId}/meetings/{meetingId}/attendanceSubmission', SubmitAttendance::class)->where($meeting)->name('.submit');
    Route::get('/{eventId}/changeRequests/move', ShowAskToMove::class)->where($event)->name('.changeRequests.move');
    Route::get('/{eventId}/changeRequests/cancel', ShowAskToCancel::class)->where($event)->name('.changeRequests.cancel');
    Route::post('/{eventId}/changeRequests', RequestChange::class)->where($event)->name('.changeRequests.send');
    Route::delete('/{eventId}/changeRequests/{eventChangeRequestId}', WithdrawChangeRequest::class)->where([...$event, 'eventChangeRequestId' => $id])->name('.changeRequests.withdraw');
});
