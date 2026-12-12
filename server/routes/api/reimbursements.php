<?php

/*
 * The operations of the reimbursements tag (docs/design.md PAY-74 to PAY-78). A person signed in asks to be paid
 * back for something they bought for the organization, with the receipt, from their own Billing, naming a class
 * they are named on where they ask from its card; they read and withdraw their own. The treasurer lists, approves,
 * declines and voids them: an approval writes a line owed to the person, paid by the payment that pays
 * instructors, or a credit on the ledger, as the approval states (PAY-75, PAY-76). Loaded under /api/v1 in the
 * api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Reimbursements\ApproveReimbursementRequest;
use App\Http\Controllers\Api\Reimbursements\CreateReimbursementRequest;
use App\Http\Controllers\Api\Reimbursements\DeclineReimbursementRequest;
use App\Http\Controllers\Api\Reimbursements\ListPersonReimbursementRequests;
use App\Http\Controllers\Api\Reimbursements\ListReimbursementRequests;
use App\Http\Controllers\Api\Reimbursements\ReadReimbursementReceipt;
use App\Http\Controllers\Api\Reimbursements\ReadReimbursementRequest;
use App\Http\Controllers\Api\Reimbursements\VoidReimbursementRequest;
use App\Http\Controllers\Api\Reimbursements\WithdrawReimbursementRequest;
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

// A person asks for their own alone, which every person signed in may; a class it names must name them as an
// instructor. A repeat sent without a key would make a second ask (API-4).
Route::post('/people/{personId}/reimbursementRequests', [CreateReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::UnknownReference, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// Every request, for a role that reads reimbursements; a person reads their own through the list of their own.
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
// Approving says money is owed or gives credit, of the weight of approving a line, so it asks a reauthentication
// given in the last few minutes (SEC-59). A key that holds the permission approves one, named as the key.
Route::post('/reimbursementRequests/{reimbursementRequestId}/approve', [ApproveReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReimbursementRequestEnded, RefusalCode::Unavailable),
    RequireIfMatch::of('reimbursementRequestId'),
]);
// Declining moves no money, as declining an application does. It is the treasurer's answer, of the one
// permission that approves (PAY-76).
Route::post('/reimbursementRequests/{reimbursementRequestId}/decline', [DeclineReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'approve'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReimbursementRequestEnded),
    KeepIdempotency::class,
    RequireIfMatch::of('reimbursementRequestId'),
]);
// Only the person who asked withdraws one, while it waits; twice is the same as once.
Route::delete('/reimbursementRequests/{reimbursementRequestId}', [WithdrawReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReimbursementRequestEnded),
    RequireIfMatch::of('reimbursementRequestId'),
]);
// A void changes what is owed or takes credit back, as voiding a payment does, so it asks a reauthentication given
// in the last few minutes (SEC-59). It is of the one permission that approves (PAY-76). A repeat with the same key
// is answered the first void (API-4); a second void is refused.
Route::post('/reimbursementRequests/{reimbursementRequestId}/void', [VoidReimbursementRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'approve'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReimbursementRequestEnded, RefusalCode::EarningNotPayable, RefusalCode::NotEnoughCredit, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIdempotencyKey::class,
    RequireIfMatch::of('reimbursementRequestId'),
]);
