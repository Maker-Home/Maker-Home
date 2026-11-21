<?php

/*
 * The operations of the legacy subscriptions tag (docs/design.md section 8.8, PAY-53, PAY-55, PAY-56,
 * PAY-58, PAY-59): the subscriptions payment companies run themselves for memberships, listed, read with
 * where a member's move to a saved method stands, and read with their history of reports; an admin's
 * acts on them by hand, making one, linking one to another membership and recording an end no report
 * gave; the subscriptions on record set beside the ones the payment companies run (MIG-35); and the
 * payments that matched no member, read and assigned. No operation moves a member (R184).
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\LegacySubscriptions\AssignHeldPayment;
use App\Http\Controllers\Api\LegacySubscriptions\CreateLegacySubscription;
use App\Http\Controllers\Api\LegacySubscriptions\EndLegacySubscription;
use App\Http\Controllers\Api\LegacySubscriptions\ListLegacySubscriptionReports;
use App\Http\Controllers\Api\LegacySubscriptions\ListLegacySubscriptions;
use App\Http\Controllers\Api\LegacySubscriptions\ReadHeldPayment;
use App\Http\Controllers\Api\LegacySubscriptions\ReadLegacySubscription;
use App\Http\Controllers\Api\LegacySubscriptions\ReadLegacySubscriptionComparison;
use App\Http\Controllers\Api\LegacySubscriptions\SetLegacySubscriptionMembership;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// Every row names its person whole with their money, so the list is refused to a caller who may not see everyone's (R129).
Route::get('/legacySubscriptions', [ListLegacySubscriptions::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyLegacySubscriptionView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A second press under the same key makes one subscription.
Route::post('/legacySubscriptions', [CreateLegacySubscription::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyLegacySubscriptionManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::UnknownReference, RefusalCode::MembershipEnded, RefusalCode::AlreadyAssigned),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The member reads their own, and the payer and the adults on their account read it too (PRM-15).
Route::get('/legacySubscriptions/{legacySubscriptionId}', [ReadLegacySubscription::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyLegacySubscriptionView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/legacySubscriptions/{legacySubscriptionId}/reports', [ListLegacySubscriptionReports::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyLegacySubscriptionView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::put('/legacySubscriptions/{legacySubscriptionId}/membership', [SetLegacySubscriptionMembership::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyLegacySubscriptionManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::MembershipEnded),
    RequireIfMatch::of('legacySubscriptionId'),
]);
// An end no report gave, acted on as a report of it is; one ended already is answered as it stands.
Route::put('/legacySubscriptions/{legacySubscriptionId}/end', [EndLegacySubscription::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyLegacySubscriptionManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PaidAfterEnd),
    RequireIfMatch::of('legacySubscriptionId'),
]);
// The subscriptions on record set beside the payment companies' own (MIG-35): the lines count everyone, so it is
// refused to a caller who may not see everyone's, and a difference about a person is given only where the caller sees them.
Route::get('/legacySubscriptionComparison', [ReadLegacySubscriptionComparison::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyLegacySubscriptionView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/heldPayments/{heldPaymentId}', [ReadHeldPayment::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyHeldPaymentView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Assigning records the payment once and links its subscription; a second press under the same key assigns it once.
Route::post('/heldPayments/{heldPaymentId}/assignments', [AssignHeldPayment::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyHeldPaymentAssign),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::MembershipEnded, RefusalCode::InChargeElsewhere, RefusalCode::CurrencyRefused, RefusalCode::AlreadyAssigned),
    KeepIdempotency::class,
    RequireIfMatch::of('heldPaymentId'),
]);
