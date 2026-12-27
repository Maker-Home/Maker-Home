<?php

/*
 * The operations of the instructor pay tag (INS-2 to INS-7). How the instructors of a program's classes,
 * and of one class, are paid is set in the pay arrangements tag; the arrangements are read on a program
 * and on a class, by a caller who sees money or may set them. What each instructor earned for a class is
 * worked out when its attendance is submitted (INS-4): a role that sees money lists every line and a
 * person their own, and the treasurer approves a line or sets the figure an instructor is to have for the
 * class, with a reason (INS-5). The treasurer records a payment made outside the system against approved
 * lines, and voids one recorded by mistake; what is owed and not paid is read by instructor, and the
 * payments are read by a role that sees money and by a person their own (INS-6). An instructor reads what
 * they are owed and were paid and the classes they taught with their own times (INS-7). An admin corrects
 * an instructor's time entry with a reason (INS-2), which is instructor pay's work. A payment may cover a
 * person's reimbursement lines, whoever they are (INS-6, PAY-75); the requests themselves are the
 * reimbursements tag's.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\InstructorPay\ApprovePersonEarning;
use App\Http\Controllers\Api\InstructorPay\CorrectPersonEarning;
use App\Http\Controllers\Api\InstructorPay\CorrectTimeEntry;
use App\Http\Controllers\Api\InstructorPay\ListAllPersonEarnings;
use App\Http\Controllers\Api\InstructorPay\ListAllPersonPayments;
use App\Http\Controllers\Api\InstructorPay\ListPersonPaymentEarnings;
use App\Http\Controllers\Api\InstructorPay\ListPersonPaymentsDue;
use App\Http\Controllers\Api\InstructorPay\ListPersonPersonEarnings;
use App\Http\Controllers\Api\InstructorPay\ListPersonPersonPayments;
use App\Http\Controllers\Api\InstructorPay\ListPersonTaughtSessions;
use App\Http\Controllers\Api\InstructorPay\ReadPersonInstructorPay;
use App\Http\Controllers\Api\InstructorPay\ReadPersonPayment;
use App\Http\Controllers\Api\InstructorPay\RecordPersonPayment;
use App\Http\Controllers\Api\InstructorPay\VoidPersonPayment;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// Every line, for a role that sees money; a person reads their own through the list of their own.
Route::get('/personEarnings', [ListAllPersonEarnings::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/personEarnings', [ListPersonPersonEarnings::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Approving a line and stating the figure an instructor is to have for a class are of the weight of
// adjusting an invoice or settling by hand, which ask a reauthentication given in the last few minutes
// (SEC-59). A repeat of an approval changes nothing. A key that holds the permission approves and sets one,
// named as the key.
Route::post('/personEarnings/{personEarningId}/approve', [ApprovePersonEarning::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('personEarningId'),
]);
Route::post('/personEarnings/{personEarningId}/correct', [CorrectPersonEarning::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    // A repeat answers the correction the first call made, and makes no second one (API-4).
    KeepIdempotency::class,
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::of('personEarningId'),
]);
Route::get('/personPaymentsDue', [ListPersonPaymentsDue::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'personPayment'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/personPayments', [ListAllPersonPayments::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Recording a payment moves no money here, but says it was paid, so it is of the weight of an approval and
// asks a reauthentication given in the last few minutes (SEC-59). A key that holds the permission records
// one, named as the key.
Route::post('/personPayments', [RecordPersonPayment::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::EarningNotPayable, RefusalCode::NothingOwed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would record the payment twice (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A person reads their own payment; another's is answered as one that does not exist.
Route::get('/personPayments/{personPaymentId}', [ReadPersonPayment::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/personPayments/{personPaymentId}/earnings', [ListPersonPaymentEarnings::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'personPayment', alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A payment recorded by mistake is voided, once, and kept; its lines are owed again.
Route::post('/personPayments/{personPaymentId}/void', [VoidPersonPayment::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PaymentVoided),
    KeepIdempotency::class,
    // A repeat answers the first void (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/people/{personId}/personPayments', [ListPersonPersonPayments::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/instructorPay', [ReadPersonInstructorPay::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'personEarning', alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/taughtSessions', [ListPersonTaughtSessions::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'personEarning', alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Taken at any time, attendance submitted or not, by a person who has just proven who they are.
Route::post('/sessions/{sessionId}/timeEntries/{personId}/correct', [CorrectTimeEntry::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::SessionCanceled, RefusalCode::Unavailable, RefusalCode::NotAClass),
    RequireIfMatch::of('timeEntry'),
]);
