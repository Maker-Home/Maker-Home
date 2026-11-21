<?php

/*
 * The operations of the instructor pay tag (docs/design.md INS-3): how the instructors of a course's
 * classes, and of one class, are paid, and each instructor's share of a class. Setting one is a permission
 * apart from the levels, which the events role and the treasurer start with; a key holds none of it. The
 * arrangements are read on a course and on a class, by a caller who sees money or may set them. What each
 * instructor earned for a class is worked out when its attendance is submitted (INS-4): a role that sees
 * money lists every line and a person their own, and the treasurer approves a line or sets the figure an
 * instructor is to have for the class, with a reason (INS-5). The treasurer records a payment made outside
 * the system against approved lines, and voids one recorded by mistake; what is owed and not paid is read
 * by instructor, and the payments are read by a role that sees money and by a person their own (INS-6).
 * An instructor questions a line of theirs, which puts it in the treasurer's queue until the treasurer
 * answers, and reads what they are owed and were paid and the classes they taught with their own times
 * (INS-7). Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\InstructorPay\AnswerInstructorEarningQuestion;
use App\Http\Controllers\Api\InstructorPay\ApproveInstructorEarning;
use App\Http\Controllers\Api\InstructorPay\ClearEventPayArrangement;
use App\Http\Controllers\Api\InstructorPay\CorrectInstructorEarning;
use App\Http\Controllers\Api\InstructorPay\ListInstructorEarnings;
use App\Http\Controllers\Api\InstructorPay\ListInstructorPayments;
use App\Http\Controllers\Api\InstructorPay\ListInstructorPaymentsDue;
use App\Http\Controllers\Api\InstructorPay\ListPersonInstructorEarnings;
use App\Http\Controllers\Api\InstructorPay\ListPersonInstructorPayments;
use App\Http\Controllers\Api\InstructorPay\ListPersonTaughtEvents;
use App\Http\Controllers\Api\InstructorPay\QuestionInstructorEarning;
use App\Http\Controllers\Api\InstructorPay\ReadInstructorPayment;
use App\Http\Controllers\Api\InstructorPay\ReadPersonInstructorPay;
use App\Http\Controllers\Api\InstructorPay\RecordInstructorPayment;
use App\Http\Controllers\Api\InstructorPay\SetCoursePayArrangement;
use App\Http\Controllers\Api\InstructorPay\SetEventPayArrangement;
use App\Http\Controllers\Api\InstructorPay\VoidInstructorPayment;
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

Route::put('/courses/{courseId}/payArrangement', [SetCoursePayArrangement::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPayArrangementSet),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused),
    RequireIfMatch::of('courseId'),
]);
// A class's arrangement changes no more once it is canceled, nor once its attendance is submitted, but for
// one set of a class submitted with none set.
Route::put('/events/{eventId}/payArrangement', [SetEventPayArrangement::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPayArrangementSet),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::EventCanceled, RefusalCode::AttendanceSubmitted),
    RequireIfMatch::of('eventId'),
]);
Route::delete('/events/{eventId}/payArrangement', [ClearEventPayArrangement::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPayArrangementSet),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::AttendanceSubmitted),
    RequireIfMatch::of('eventId'),
]);
// Every line, for a role that sees money; a person reads their own through the list of their own.
Route::get('/instructorEarnings', [ListInstructorEarnings::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyInstructorPayView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/instructorEarnings', [ListPersonInstructorEarnings::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyInstructorPayView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Approving a line and stating the figure an instructor is to have for a class are of the weight of
// adjusting an invoice or settling by hand, which ask a reauthentication given in the last few minutes
// (SEC-59). A repeat of an approval changes nothing. A key that holds the permission approves and sets one,
// named as the key.
Route::put('/instructorEarnings/{instructorEarningId}/approval', [ApproveInstructorEarning::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyInstructorPayManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('instructorEarningId'),
]);
Route::post('/instructorEarnings/{instructorEarningId}/corrections', [CorrectInstructorEarning::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyInstructorPayManage),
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
    CheckPermission::using(Permission::MoneyInstructorPayView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/instructorPayments', [ListInstructorPayments::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyInstructorPayView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Recording a payment moves no money here, but says it was paid, so it is of the weight of an approval and
// asks a reauthentication given in the last few minutes (SEC-59). A key that holds the permission records
// one, named as the key.
Route::post('/instructorPayments', [RecordInstructorPayment::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyInstructorPayManage),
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
    CheckPermission::namingPerson(Permission::MoneyInstructorPayView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A payment recorded by mistake is voided, once, and kept; its lines are owed again.
Route::post('/instructorPayments/{instructorPaymentId}/void', [VoidInstructorPayment::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyInstructorPayManage),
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
    CheckPermission::namingPerson(Permission::MoneyInstructorPayView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Only the line's own instructor questions it, through the relationship own, which no role gives; a
// question waits for the treasurer's answer, and the line may be questioned again once it is answered.
Route::put('/instructorEarnings/{instructorEarningId}/question', [QuestionInstructorEarning::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyInstructorEarningQuestion),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AlreadyQuestioned, RefusalCode::Unavailable),
    RequireIfMatch::of('instructorEarningId'),
]);
// The treasurer answers, once; a key that holds the permission answers, named as the key.
Route::put('/instructorEarnings/{instructorEarningId}/question/answer', [AnswerInstructorEarningQuestion::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyInstructorPayManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('instructorEarningId'),
]);
// What a person is owed and was paid in a year; a person reads their own.
Route::get('/people/{personId}/instructorPay', [ReadPersonInstructorPay::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyInstructorPayView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The classes a person taught in a year, with their own times and no other instructor's.
Route::get('/people/{personId}/taughtEvents', [ListPersonTaughtEvents::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyInstructorPayView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
