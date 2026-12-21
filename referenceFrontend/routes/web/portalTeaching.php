<?php

/*
 * Teaching, on the member's side (docs/design.md POR-12, EVT-9, EVT-10, EVT-11): `GET /portal/teaching`, the
 * Teaching page. Under it stand which roster to open, which Roster in the home's Utilities card asks
 * (POR-22), a class's roster (its photos are App\Http\Controllers\Photos\ShowPhoto), a person's photo drawn large, which a tap
 * on it opens, a person's sheet that More on their row opens, each mark of the roster with its Undo, the form that names the certifications a person
 * earned, Scan, the page that the card's Scan opens in the modal, and a code scanned, which comes back to it; the walk-in's page
 * that Walk-in opens, its New code and Add another walk-in, which come back to it, and Close of its code (EVT-40); the page of
 * a person's code to sign that Show code opens, its New code, which comes back to it, and Close of its code (AGR-6); Start
 * class, End class, and Submit attendance. Each other mark and press comes back to the roster.
 * Schedule a class is its form and the press that sends it, which lands on the new class's roster.
 * Ask to move and Ask to cancel are each a form, which one press sends, and Withdraw takes back a request
 * still waiting; each lands on the class's roster. Ask for a reimbursement is a form sent with its receipt's
 * pictures, and Withdraw takes back a reimbursement request still waiting; each lands on the class's roster
 * (PAY-74). Note is the form that writes the session's note, beside Links. Links is the form that sets the class's own links and
 * the press that sends them whole, which lands on the class's roster. The class's options, which Class options on the
 * card opens, hold those acts, and Point here and Release, on the card of the check-in tablets (HW-11), which point a
 * tablet at the class and release it and land back on the options. The class's threads list the people who wrote,
 * each opening their thread.
 * The practice class (EVT-48, POR-21) is a class like any other, which the server serves, under its own id:
 * beside its card stand Start over, and Take the tour, a link, which sets the class for its guided tour; each
 * comes back to its card.
 * Withdraw takes back an offer to teach still open, and Pause my teaching or Resume my teaching marks
 * the person for a class they teach; each lands on the Teaching page.
 * The messages about one person's registration, which Messages on their sheet and the Reply link of a
 * student's message open, and the press that sends a reply, landing back on the thread (EVT-46).
 * Interested in teaching a class (EVT-41, EVT-18) is its form, and the press that sends it, which
 * applies to teach a class or offers to teach what needs a teacher; Withdraw takes back an application
 * still open; each lands on the Teaching page.
 * Every route passes the sign-in door, and each marks Teaching in the member's menu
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
use App\Http\Controllers\Portal\Teaching\EndSession;
use App\Http\Controllers\Portal\Teaching\MakeSignatureRequest;
use App\Http\Controllers\Portal\Teaching\MarkCompleted;
use App\Http\Controllers\Portal\Teaching\MarkNoShow;
use App\Http\Controllers\Portal\Teaching\MarkNotCompleted;
use App\Http\Controllers\Portal\Teaching\Practice\PracticeResets;
use App\Http\Controllers\Portal\Teaching\RemoveCheckIn;
use App\Http\Controllers\Portal\Teaching\RequestChange;
use App\Http\Controllers\Portal\Teaching\ScanCode;
use App\Http\Controllers\Portal\Teaching\ScheduleSession;
use App\Http\Controllers\Portal\Teaching\SendSessionMessage;
use App\Http\Controllers\Portal\Teaching\SendTeachingMessage;
use App\Http\Controllers\Portal\Teaching\SetSessionLinks;
use App\Http\Controllers\Portal\Teaching\SetSessionNote;
use App\Http\Controllers\Portal\Teaching\ShowApplyToTeach;
use App\Http\Controllers\Portal\Teaching\ShowAskToCancel;
use App\Http\Controllers\Portal\Teaching\ShowAskToMove;
use App\Http\Controllers\Portal\Teaching\ShowClassMessages;
use App\Http\Controllers\Portal\Teaching\ShowClassOptions;
use App\Http\Controllers\Portal\Teaching\ShowMarkCompleted;
use App\Http\Controllers\Portal\Teaching\ShowMarkNotCompleted;
use App\Http\Controllers\Portal\Teaching\ShowRosterChooser;
use App\Http\Controllers\Portal\Teaching\ShowRosterPerson;
use App\Http\Controllers\Portal\Teaching\ShowRosterPhoto;
use App\Http\Controllers\Portal\Teaching\ShowScan;
use App\Http\Controllers\Portal\Teaching\ShowScheduleSession;
use App\Http\Controllers\Portal\Teaching\ShowSessionLinks;
use App\Http\Controllers\Portal\Teaching\ShowSessionMessage;
use App\Http\Controllers\Portal\Teaching\ShowSessionNote;
use App\Http\Controllers\Portal\Teaching\ShowSigningCode;
use App\Http\Controllers\Portal\Teaching\ShowTeaching;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Controllers\Portal\Teaching\ShowTeachingMessages;
use App\Http\Controllers\Portal\Teaching\ShowWalkIn;
use App\Http\Controllers\Portal\Teaching\StartSession;
use App\Http\Controllers\Portal\Teaching\SubmitAttendance;
use App\Http\Controllers\Portal\Teaching\WithdrawChangeRequest;
use App\Http\Controllers\Portal\Teaching\WithdrawInstructorApplication;
use App\Http\Controllers\Portal\Teaching\WithdrawTeachingOffer;
use App\Http\Middleware\RequireSignIn;
use App\Services\Sessions\CheckInTabletsCard;
use App\Support\Ids;
use App\Support\Sessions\PracticeId;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;
$session = ['sessionId' => $id];
$practice = ['sessionId' => PracticeId::PREFIX.'[A-Za-z0-9]{'.(Ids::LENGTH - strlen(PracticeId::PREFIX)).'}'];
$registration = [...$session, 'registrationId' => $id];
$checkIn = [...$registration, 'checkInId' => $id];
$person = '/{sessionId}/registrations/{registrationId}';

Route::prefix('portal/teaching')->middleware(RequireSignIn::ALIAS)->name('portal.teaching')->group(function () use ($session, $registration, $checkIn, $person, $id, $practice): void {
    Route::get('/', ShowTeaching::class)->name('');
    Route::get('/sessions/new', ShowScheduleSession::class)->name('.sessions.new');
    Route::post('/sessions', ScheduleSession::class)->name('.sessions.create');
    Route::delete('/offers/{teachingOfferId}', WithdrawTeachingOffer::class)->where('teachingOfferId', $id)->name('.offers.withdraw');
    Route::patch('/programs/{programId}/instructor', ChangeActive::class)->where('programId', $id)->name('.programs.instructor');
    Route::get('/applications/new', ShowApplyToTeach::class)->name('.applications.new');
    Route::post('/applications', ApplyToTeach::class)->name('.applications.send');
    Route::delete('/applications/{instructorApplicationId}', WithdrawInstructorApplication::class)->where('instructorApplicationId', $id)->name('.applications.withdraw');
    Route::get('/roster', ShowRosterChooser::class)->name('.roster');
    Route::get('/{sessionId}', ShowTeachingCard::class)->where($session)->name('.session');
    Route::get('/{sessionId}/options', ShowClassOptions::class)->where($session)->name('.options');
    Route::get('/{sessionId}/messages', ShowClassMessages::class)->where($session)->name('.threads');
    Route::post('/{sessionId}/reset', [PracticeResets::class, 'startOver'])->where($practice)->name('.practice.startOver');
    Route::get('/{sessionId}/tour', [PracticeResets::class, 'tour'])->where($practice)->name('.practice.tour');
    Route::get($person, ShowRosterPerson::class)->where($registration)->name('.person');
    Route::get($person.'/photo', ShowRosterPhoto::class)->where($registration)->name('.photo');
    Route::post($person.'/check-in', CheckIn::class)->where($registration)->name('.checkIn');
    Route::patch($person.'/check-ins/{checkInId}', ChangeCheckIn::class)->where($checkIn)->name('.checkIns');
    Route::delete($person.'/check-ins/{checkInId}', RemoveCheckIn::class)->where($checkIn)->name('.checkIns.remove');
    Route::post($person.'/check-ins/{checkInId}/signature-requests', MakeSignatureRequest::class)->where($checkIn)->name('.signatureRequests');
    Route::put($person.'/no-show', MarkNoShow::class)->where($registration)->name('.noShow');
    Route::delete($person.'/no-show', ClearNoShow::class)->where($registration)->name('.noShow.clear');
    Route::get($person.'/completion', ShowMarkCompleted::class)->where($registration)->name('.completion.show');
    Route::put($person.'/completion', MarkCompleted::class)->where($registration)->name('.completion');
    Route::delete($person.'/completion', ClearCompleted::class)->where($registration)->name('.completion.clear');
    Route::get($person.'/did-not-complete', ShowMarkNotCompleted::class)->where($registration)->name('.notCompleted.show');
    Route::put($person.'/did-not-complete', MarkNotCompleted::class)->where($registration)->name('.notCompleted');
    Route::get($person.'/signing-code', ShowSigningCode::class)->where($registration)->name('.signingCode');
    Route::get('/{sessionId}/scan', ShowScan::class)->where($session)->name('.scan.show');
    Route::post('/{sessionId}/scan', ScanCode::class)->where($session)->name('.scan');
    Route::get('/{sessionId}/walk-in', ShowWalkIn::class)->where($session)->name('.walkIn');
    Route::post('/{sessionId}/walk-in-codes', AddWalkIn::class)->where($session)->name('.walkInCodes');
    Route::delete('/{sessionId}/walk-in-code', CloseWalkInCode::class)->where($session)->name('.walkInCode.close');
    Route::delete('/{sessionId}/signing-code', CloseSigningCode::class)->where($session)->name('.signingCode.close');
    Route::put('/{sessionId}/start', StartSession::class)->where($session)->name('.start');
    Route::put('/{sessionId}/end', EndSession::class)->where($session)->name('.end');
    Route::post('/{sessionId}/attendance-submission', SubmitAttendance::class)->where($session)->name('.submit');
    Route::get('/{sessionId}/change-requests/move', ShowAskToMove::class)->where($session)->name('.changeRequests.move');
    Route::get('/{sessionId}/change-requests/cancel', ShowAskToCancel::class)->where($session)->name('.changeRequests.cancel');
    Route::post('/{sessionId}/change-requests', RequestChange::class)->where($session)->name('.changeRequests.send');
    Route::delete('/{sessionId}/change-requests/{sessionChangeRequestId}', WithdrawChangeRequest::class)->where([...$session, 'sessionChangeRequestId' => $id])->name('.changeRequests.withdraw');
    Route::get('/{sessionId}/reimbursements/new', ShowAskReimbursement::class)->where($session)->name('.reimbursements.new');
    Route::post('/{sessionId}/reimbursements', AskReimbursement::class)->where($session)->name('.reimbursements.send');
    Route::delete('/{sessionId}/reimbursements/{reimbursementRequestId}', WithdrawReimbursement::class)->where([...$session, 'reimbursementRequestId' => $id])->name('.reimbursements.withdraw');
    Route::get('/{sessionId}/registrations/{registrationId}/messages', ShowTeachingMessages::class)->where([...$session, 'registrationId' => $id])->name('.messages');
    Route::post('/{sessionId}/registrations/{registrationId}/messages', SendTeachingMessage::class)->where([...$session, 'registrationId' => $id])->name('.messages.send');
    Route::get('/{sessionId}/message', ShowSessionMessage::class)->where($session)->name('.message');
    Route::post('/{sessionId}/message', SendSessionMessage::class)->where($session)->name('.message.send');
    Route::get('/{sessionId}/links', ShowSessionLinks::class)->where($session)->name('.links');
    Route::put('/{sessionId}/links', SetSessionLinks::class)->where($session)->name('.links.set');
    Route::get('/{sessionId}/note', ShowSessionNote::class)->where($session)->name('.note');
    Route::patch('/{sessionId}/note', SetSessionNote::class)->where($session)->name('.note.set');
    Route::put('/{sessionId}/check-in-tablets/{hardwareId}', PointCheckInTablet::class)->where([...$session, 'hardwareId' => $id])->defaults(CheckInTabletsCard::BACK_TO, 'portal.teaching.options')->name('.checkInTablets.point');
    Route::delete('/{sessionId}/check-in-tablets/{hardwareId}', ReleaseCheckInTablet::class)->where([...$session, 'hardwareId' => $id])->defaults(CheckInTabletsCard::BACK_TO, 'portal.teaching.options')->name('.checkInTablets.release');
});
