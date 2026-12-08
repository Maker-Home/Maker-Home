<?php

/*
 * The operations of the instructor pay tag (docs/design.md INS-2 to INS-7). How the instructors of a
 * course's classes, and of one class, are paid is set in the pay arrangements tag; the
 * arrangements are read on a course and on a class, by a caller who sees money or may set them. What each
 * instructor earned for a class is worked out when its attendance is submitted (INS-4): a role that sees
 * money lists every line and a person their own, and the treasurer approves a line or sets the figure an
 * instructor is to have for the class, with a reason (INS-5). The treasurer records a payment made outside
 * the system against approved lines, and voids one recorded by mistake; what is owed and not paid is read
 * by instructor, and the payments are read by a role that sees money and by a person their own (INS-6).
 * An instructor reads what they are owed and were paid and the classes they taught with their own times
 * (INS-7). An admin corrects an instructor's time entry with a reason (INS-2), which is instructor pay's
 * work. An instructor of a class asks for a reimbursement on it with the receipt, reads and withdraws their
 * own; the treasurer lists, approves, declines and voids them, and an approval is a line of the instructor's
 * pay (INS-9 to INS-12). Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\InstructorPay\ApproveInstructorEarning;
use App\Http\Controllers\Api\InstructorPay\ApproveReimbursementRequest;
use App\Http\Controllers\Api\InstructorPay\CorrectInstructorEarning;
use App\Http\Controllers\Api\InstructorPay\CorrectTimeEntry;
use App\Http\Controllers\Api\InstructorPay\CreateReimbursementRequest;
use App\Http\Controllers\Api\InstructorPay\DeclineReimbursementRequest;
use App\Http\Controllers\Api\InstructorPay\ListInstructorEarnings;
use App\Http\Controllers\Api\InstructorPay\ListInstructorPayments;
use App\Http\Controllers\Api\InstructorPay\ListInstructorPaymentsDue;
use App\Http\Controllers\Api\InstructorPay\ListPersonInstructorEarnings;
use App\Http\Controllers\Api\InstructorPay\ListPersonInstructorPayments;
use App\Http\Controllers\Api\InstructorPay\ListPersonReimbursementRequests;
use App\Http\Controllers\Api\InstructorPay\ListPersonTaughtEvents;
use App\Http\Controllers\Api\InstructorPay\ListReimbursementRequests;
use App\Http\Controllers\Api\InstructorPay\ReadInstructorPayment;
use App\Http\Controllers\Api\InstructorPay\ReadPersonInstructorPay;
use App\Http\Controllers\Api\InstructorPay\ReadReimbursementReceipt;
use App\Http\Controllers\Api\InstructorPay\ReadReimbursementRequest;
use App\Http\Controllers\Api\InstructorPay\RecordInstructorPayment;
use App\Http\Controllers\Api\InstructorPay\VoidInstructorPayment;
use App\Http\Controllers\Api\InstructorPay\VoidReimbursementRequest;
use App\Http\Controllers\Api\InstructorPay\WithdrawReimbursementRequest;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// Every line, for a role that sees money; a person reads their own through the list of their own.
Route::get('/instructorEarnings', [ListInstructorEarnings::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/instructorEarnings', [ListPersonInstructorEarnings::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Approving a line and stating the figure an instructor is to have for a class are of the weight of
// adjusting an invoice or settling by hand, which ask a reauthentication given in the last few minutes
// (SEC-59). A repeat of an approval changes nothing. A key that holds the permission approves and sets one,
// named as the key.
Route::post('/instructorEarnings/{instructorEarningId}/approve', [ApproveInstructorEarning::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('instructorEarningId'),
]);
Route::post('/instructorEarnings/{instructorEarningId}/correct', [CorrectInstructorEarning::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    // A repeat answers the correction the first call made, and makes no second one (API-4).
    KeepIdempotency::class,
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::of('instructorEarningId'),
]);
// What each instructor is owed and not paid yet, one item for each instructor and currency.
Route::get('/instructorPaymentsDue', [ListInstructorPaymentsDue::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'instructorPayment'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/instructorPayments', [ListInstructorPayments::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Recording a payment moves no money here, but says it was paid, so it is of the weight of an approval and
// asks a reauthentication given in the last few minutes (SEC-59). A key that holds the permission records
// one, named as the key.
Route::post('/instructorPayments', [RecordInstructorPayment::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::EarningNotPayable, RefusalCode::NothingOwed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would record the payment twice (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A person reads their own payment; another's is answered as one that does not exist.
Route::get('/instructorPayments/{instructorPaymentId}', [ReadInstructorPayment::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A payment recorded by mistake is voided, once, and kept; its lines are owed again.
Route::post('/instructorPayments/{instructorPaymentId}/void', [VoidInstructorPayment::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PaymentVoided),
    KeepIdempotency::class,
    // A repeat answers the first void (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/people/{personId}/instructorPayments', [ListPersonInstructorPayments::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// What a person is owed and was paid in a year; a person reads their own.
Route::get('/people/{personId}/instructorPay', [ReadPersonInstructorPay::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'instructorEarning', alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The classes a person taught in a year, with their own times and no other instructor's.
Route::get('/people/{personId}/taughtEvents', [ListPersonTaughtEvents::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'instructorEarning', alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Taken at any time, attendance submitted or not, by a person who has just proven who they are.
Route::post('/eventMeetings/{meetingId}/timeEntries/{personId}/correct', [CorrectTimeEntry::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::Unavailable),
    RequireIfMatch::of('timeEntry'),
]);
// Only an instructor of the class asks, through the relationship, while their second factor is live; a class
// canceled or submitted takes one as any. A repeat sent without a key would make a second ask (API-4).
Route::post('/events/{eventId}/reimbursementRequests', [CreateReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// Every request, for a role that reads instructor pay; a person reads their own through the list of their own.
Route::get('/reimbursementRequests', [ListReimbursementRequests::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/reimbursementRequests', [ListPersonReimbursementRequests::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A person reads their own request; another's is answered as one that does not exist.
Route::get('/reimbursementRequests/{reimbursementRequestId}', [ReadReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A receipt is a part of its request, read by whoever may read the request.
Route::get('/reimbursementRequests/{reimbursementRequestId}/receipts/{receiptId}', [ReadReimbursementReceipt::class, '__invoke'])->middleware([
    CheckPermission::partOf('reimbursementRequest', alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
// Approving says money is owed, of the weight of approving a line, so it asks a reauthentication given in the
// last few minutes (SEC-59). A key that holds the permission approves one, named as the key.
Route::post('/reimbursementRequests/{reimbursementRequestId}/approve', [ApproveReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReimbursementRequestEnded, RefusalCode::Unavailable),
    RequireIfMatch::of('reimbursementRequestId'),
]);
// Declining moves no money, as declining an application does.
Route::post('/reimbursementRequests/{reimbursementRequestId}/decline', [DeclineReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReimbursementRequestEnded),
    KeepIdempotency::class,
    RequireIfMatch::of('reimbursementRequestId'),
]);
// Only the instructor who asked withdraws one, while it waits; twice is the same as once.
Route::delete('/reimbursementRequests/{reimbursementRequestId}', [WithdrawReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReimbursementRequestEnded),
    RequireIfMatch::of('reimbursementRequestId'),
]);
// A void changes what is owed, as voiding a payment does, so it asks a reauthentication given in the last few
// minutes (SEC-59). A repeat with the same key is answered the first void (API-4); a second void is refused.
Route::post('/reimbursementRequests/{reimbursementRequestId}/void', [VoidReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReimbursementRequestEnded, RefusalCode::EarningNotPayable, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIdempotencyKey::class,
    RequireIfMatch::of('reimbursementRequestId'),
]);
