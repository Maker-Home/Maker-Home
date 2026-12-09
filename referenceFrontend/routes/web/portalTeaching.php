<?php

/*
 * Teaching, on the member's side (docs/design.md POR-12, EVT-9, EVT-10, EVT-11), which the page of classes
 * holds (routes/web/portalClasses.php, POR-8): `GET /portal/teaching`
 * answers 301 to it. Under it stand which roster to open, which Roster in the home's Utilities card asks
 * (POR-22), a class's roster at one meeting (its photos are App\Http\Controllers\Photos\ShowPhoto), a person's sheet that More
 * on their row opens, each mark of the roster with its Undo, the form that names the certifications a person
 * earned, a code scanned, Add a walk-in and Close of its code (EVT-40), a signature request for a person
 * waiting to sign and Close of its code (AGR-6), Start class, End class, and Submit attendance. Each mark and each press comes back to the roster at the meeting it was made at,
 * at the address of the roster it was pressed on (App\Http\Middleware\BackToRoster).
 * Schedule a class is its form and the press that sends it, which lands on the new class's roster.
 * Ask to move and Ask to cancel are each a form, which one press sends, and Withdraw takes back a request
 * still waiting; each lands on the class's roster. Ask for a reimbursement is a form sent with its receipt's
 * pictures, and Withdraw takes back a reimbursement request still waiting; each lands on the class's roster
 * (PAY-74). Links is the form that sets the class's own links and
 * the press that sends them whole, which lands on the class's roster. Point here and Release, on the card of the check-in
 * tablets (HW-11), point a tablet at the class and release it, and land there too.
 * The practice class (POR-21) is its card under `portal/teaching/practice`, with a person's sheet, one route
 * for each form the real card sends, the press that stands for a person signing, Start over, and
 * Take the tour, which sets the class for its guided tour, a link; each changes the session alone, calls no operation, and comes back to the practice card.
 * Withdraw takes back an offer to teach still open, and Pause my teaching or Resume my teaching marks
 * the person for a course they teach; each lands on Classes.
 * The messages about one person's registration, which Messages on their sheet and the Reply link of a
 * student's message open, and the press that sends a reply, landing back on the thread (EVT-46).
 * Interested in teaching a course (EVT-41, EVT-18) is its form, and the press that sends it, which
 * applies to teach a course or offers to teach what needs a teacher; Withdraw takes back an application
 * still open; each lands on Classes.
 * Every route but the redirect passes the sign-in door, and each marks Classes in the member's menu
 * (App\Providers\PortalClassesServiceProvider). App\Providers\PortalTeachingServiceProvider adds the card
 * to the member's home.
 */

declare(strict_types=1);

use App\Http\Controllers\Hardware\Tablet\PointCheckInTablet;
use App\Http\Controllers\Hardware\Tablet\ReleaseCheckInTablet;
use App\Http\Controllers\Portal\Reimbursements\AskReimbursement;
use App\Http\Controllers\Portal\Reimbursements\ShowAskReimbursement;
use App\Http\Controllers\Portal\Reimbursements\WithdrawReimbursement;
use App\Http\Controllers\Portal\Teaching\AddWalkIn;
use App\Http\Controllers\Portal\Teaching\ApplyToTeach;
use App\Http\Controllers\Portal\Teaching\ChangeActive;
use App\Http\Controllers\Portal\Teaching\ChangeCheckIn;
use App\Http\Controllers\Portal\Teaching\CheckIn;
use App\Http\Controllers\Portal\Teaching\ClearCompleted;
use App\Http\Controllers\Portal\Teaching\ClearNoShow;
use App\Http\Controllers\Portal\Teaching\CloseSigningCode;
use App\Http\Controllers\Portal\Teaching\CloseWalkInCode;
use App\Http\Controllers\Portal\Teaching\EndClass;
use App\Http\Controllers\Portal\Teaching\MakeSignatureRequest;
use App\Http\Controllers\Portal\Teaching\MarkCompleted;
use App\Http\Controllers\Portal\Teaching\MarkNoShow;
use App\Http\Controllers\Portal\Teaching\MarkNotCompleted;
use App\Http\Controllers\Portal\Teaching\Practice\PracticeChangeRequests;
use App\Http\Controllers\Portal\Teaching\Practice\PracticeMarks;
use App\Http\Controllers\Portal\Teaching\Practice\PracticePresses;
use App\Http\Controllers\Portal\Teaching\Practice\ShowPracticeCard;
use App\Http\Controllers\Portal\Teaching\RemoveCheckIn;
use App\Http\Controllers\Portal\Teaching\RequestChange;
use App\Http\Controllers\Portal\Teaching\ScanCode;
use App\Http\Controllers\Portal\Teaching\ScheduleClass;
use App\Http\Controllers\Portal\Teaching\SendClassMessage;
use App\Http\Controllers\Portal\Teaching\SendTeachingMessage;
use App\Http\Controllers\Portal\Teaching\SetClassLinks;
use App\Http\Controllers\Portal\Teaching\ShowApplyToTeach;
use App\Http\Controllers\Portal\Teaching\ShowAskToCancel;
use App\Http\Controllers\Portal\Teaching\ShowAskToMove;
use App\Http\Controllers\Portal\Teaching\ShowClassLinks;
use App\Http\Controllers\Portal\Teaching\ShowClassMessage;
use App\Http\Controllers\Portal\Teaching\ShowMarkCompleted;
use App\Http\Controllers\Portal\Teaching\ShowMarkNotCompleted;
use App\Http\Controllers\Portal\Teaching\ShowRosterChooser;
use App\Http\Controllers\Portal\Teaching\ShowRosterPerson;
use App\Http\Controllers\Portal\Teaching\ShowScheduleClass;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Controllers\Portal\Teaching\ShowTeachingMessages;
use App\Http\Controllers\Portal\Teaching\StartClass;
use App\Http\Controllers\Portal\Teaching\SubmitAttendance;
use App\Http\Controllers\Portal\Teaching\WithdrawChangeRequest;
use App\Http\Controllers\Portal\Teaching\WithdrawInstructorApplication;
use App\Http\Controllers\Portal\Teaching\WithdrawTeachingOffer;
use App\Http\Middleware\BackToRoster;
use App\Http\Middleware\RequireSignIn;
use App\Services\Events\CheckInTabletsCard;
use App\Services\Portal\PracticeClass;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';
$event = ['eventId' => $id];
$meeting = [...$event, 'meetingId' => $id];
$registration = [...$meeting, 'eventRegistrationId' => $id];
$checkIn = [...$registration, 'eventCheckInId' => $id];
$person = '/{eventId}/meetings/{meetingId}/registrations/{eventRegistrationId}';

Route::permanentRedirect('portal/teaching', '/portal/classes');

Route::prefix('portal/teaching')->middleware([RequireSignIn::ALIAS, BackToRoster::class.':portal.teaching.class'])->name('portal.teaching')->group(function () use ($event, $meeting, $registration, $checkIn, $person, $id): void {
    Route::get('/schedule', ShowScheduleClass::class)->name('.schedule');
    Route::post('/schedule', ScheduleClass::class)->name('.schedule.send');
    Route::prefix('practice')->name('.practice')->group(function (): void {
        $practicePerson = ['person' => PracticeClass::PERSON_PATTERN];
        Route::get('/', ShowPracticeCard::class)->name('.card');
        Route::delete('/', [PracticePresses::class, 'startOver'])->name('.startOver');
        Route::get('/tour', [PracticePresses::class, 'tour'])->name('.tour');
        Route::get('/people/{person}', [PracticeMarks::class, 'sheet'])->where($practicePerson)->name('.person');
        Route::post('/people/{person}/checkIn', [PracticeMarks::class, 'checkIn'])->where($practicePerson)->name('.checkIn');
        Route::patch('/people/{person}/checkIn', [PracticeMarks::class, 'changeCheckIn'])->where($practicePerson)->name('.checkIn.change');
        Route::delete('/people/{person}/checkIn', [PracticeMarks::class, 'removeCheckIn'])->where($practicePerson)->name('.checkIn.remove');
        Route::put('/people/{person}/noShow', [PracticeMarks::class, 'markNoShow'])->where($practicePerson)->name('.noShow');
        Route::delete('/people/{person}/noShow', [PracticeMarks::class, 'clearNoShow'])->where($practicePerson)->name('.noShow.clear');
        Route::put('/people/{person}/completion', [PracticeMarks::class, 'markCompleted'])->where($practicePerson)->name('.completion');
        Route::delete('/people/{person}/completion', [PracticeMarks::class, 'clearCompleted'])->where($practicePerson)->name('.completion.clear');
        Route::put('/people/{person}/signature', [PracticeMarks::class, 'sign'])->where($practicePerson)->name('.signature');
        Route::post('/people/{person}/signatureRequests', [PracticeMarks::class, 'requestSignature'])->where($practicePerson)->name('.signatureRequests');
        Route::post('/scan', [PracticePresses::class, 'scan'])->name('.scan');
        Route::post('/walkInCodes', [PracticePresses::class, 'makeWalkIn'])->name('.walkInCodes');
        Route::delete('/walkInCode', [PracticePresses::class, 'closeWalkIn'])->name('.walkInCode.close');
        Route::delete('/signingCode', [PracticePresses::class, 'closeSigningCode'])->name('.signingCode.close');
        Route::put('/start', [PracticePresses::class, 'start'])->name('.start');
        Route::post('/attendanceSubmission', [PracticePresses::class, 'submit'])->name('.submit');
        Route::get('/changeRequests/move', [PracticeChangeRequests::class, 'move'])->name('.changeRequests.move');
        Route::get('/changeRequests/cancel', [PracticeChangeRequests::class, 'cancel'])->name('.changeRequests.cancel');
        Route::post('/changeRequests', [PracticeChangeRequests::class, 'send'])->name('.changeRequests.send');
        Route::delete('/changeRequests', [PracticeChangeRequests::class, 'withdraw'])->name('.changeRequests.withdraw');
    });
    Route::delete('/offers/{teachingOfferId}', WithdrawTeachingOffer::class)->where('teachingOfferId', $id)->name('.offers.withdraw');
    Route::patch('/courses/{courseId}/instructor', ChangeActive::class)->where('courseId', $id)->name('.courses.instructor');
    Route::get('/applications/new', ShowApplyToTeach::class)->name('.applications.new');
    Route::post('/applications', ApplyToTeach::class)->name('.applications.send');
    Route::delete('/applications/{instructorApplicationId}', WithdrawInstructorApplication::class)->where('instructorApplicationId', $id)->name('.applications.withdraw');
    Route::get('/roster', ShowRosterChooser::class)->name('.roster');
    Route::get('/{eventId}', ShowTeachingCard::class)->where($event)->name('.class');
    Route::get('/{eventId}/meetings/{meetingId}', ShowTeachingCard::class)->where($meeting)->name('.meeting');
    Route::get($person, ShowRosterPerson::class)->where($registration)->name('.person');
    Route::post($person.'/checkIn', CheckIn::class)->where($registration)->name('.checkIn');
    Route::patch($person.'/checkIns/{eventCheckInId}', ChangeCheckIn::class)->where($checkIn)->name('.checkIns');
    Route::delete($person.'/checkIns/{eventCheckInId}', RemoveCheckIn::class)->where($checkIn)->name('.checkIns.remove');
    Route::post($person.'/checkIns/{eventCheckInId}/signatureRequests', MakeSignatureRequest::class)->where($checkIn)->name('.signatureRequests');
    Route::put($person.'/noShow', MarkNoShow::class)->where($registration)->name('.noShow');
    Route::delete($person.'/noShow', ClearNoShow::class)->where($registration)->name('.noShow.clear');
    Route::get($person.'/completion', ShowMarkCompleted::class)->where($registration)->name('.completion.show');
    Route::put($person.'/completion', MarkCompleted::class)->where($registration)->name('.completion');
    Route::delete($person.'/completion', ClearCompleted::class)->where($registration)->name('.completion.clear');
    Route::get($person.'/didNotComplete', ShowMarkNotCompleted::class)->where($registration)->name('.notCompleted.show');
    Route::put($person.'/didNotComplete', MarkNotCompleted::class)->where($registration)->name('.notCompleted');
    Route::post('/{eventId}/meetings/{meetingId}/scan', ScanCode::class)->where($meeting)->name('.scan');
    Route::post('/{eventId}/meetings/{meetingId}/walkInCodes', AddWalkIn::class)->where($meeting)->name('.walkInCodes');
    Route::delete('/{eventId}/meetings/{meetingId}/walkInCode', CloseWalkInCode::class)->where($meeting)->name('.walkInCode.close');
    Route::delete('/{eventId}/meetings/{meetingId}/signingCode', CloseSigningCode::class)->where($meeting)->name('.signingCode.close');
    Route::put('/{eventId}/meetings/{meetingId}/start', StartClass::class)->where($meeting)->name('.start');
    Route::put('/{eventId}/meetings/{meetingId}/end', EndClass::class)->where($meeting)->name('.end');
    Route::post('/{eventId}/meetings/{meetingId}/attendanceSubmission', SubmitAttendance::class)->where($meeting)->name('.submit');
    Route::get('/{eventId}/changeRequests/move', ShowAskToMove::class)->where($event)->name('.changeRequests.move');
    Route::get('/{eventId}/changeRequests/cancel', ShowAskToCancel::class)->where($event)->name('.changeRequests.cancel');
    Route::post('/{eventId}/changeRequests', RequestChange::class)->where($event)->name('.changeRequests.send');
    Route::delete('/{eventId}/changeRequests/{eventChangeRequestId}', WithdrawChangeRequest::class)->where([...$event, 'eventChangeRequestId' => $id])->name('.changeRequests.withdraw');
    Route::get('/{eventId}/reimbursements/new', ShowAskReimbursement::class)->where($event)->name('.reimbursements.new');
    Route::post('/{eventId}/reimbursements', AskReimbursement::class)->where($event)->name('.reimbursements.send');
    Route::delete('/{eventId}/reimbursements/{reimbursementRequestId}', WithdrawReimbursement::class)->where([...$event, 'reimbursementRequestId' => $id])->name('.reimbursements.withdraw');
    Route::get('/{eventId}/registrations/{eventRegistrationId}/messages', ShowTeachingMessages::class)->where([...$event, 'eventRegistrationId' => $id])->name('.messages');
    Route::post('/{eventId}/registrations/{eventRegistrationId}/messages', SendTeachingMessage::class)->where([...$event, 'eventRegistrationId' => $id])->name('.messages.send');
    Route::get('/{eventId}/message', ShowClassMessage::class)->where($event)->name('.message');
    Route::post('/{eventId}/message', SendClassMessage::class)->where($event)->name('.message.send');
    Route::get('/{eventId}/links', ShowClassLinks::class)->where($event)->name('.links');
    Route::put('/{eventId}/links', SetClassLinks::class)->where($event)->name('.links.set');
    Route::put('/{eventId}/checkInTablets/{hardwareId}', PointCheckInTablet::class)->where([...$event, 'hardwareId' => $id])->defaults(CheckInTabletsCard::BACK_TO, 'portal.teaching.class')->name('.checkInTablets.point');
    Route::delete('/{eventId}/checkInTablets/{hardwareId}', ReleaseCheckInTablet::class)->where([...$event, 'hardwareId' => $id])->defaults(CheckInTabletsCard::BACK_TO, 'portal.teaching.class')->name('.checkInTablets.release');
});
