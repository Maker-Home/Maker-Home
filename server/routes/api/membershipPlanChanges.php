<?php

/*
 * The operations of the membership plan changes tag (docs/design.md MEM-7): a change of a membership's plan
 * previewed, made and removed. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\MembershipPlanChanges\ChangeMembershipPlan;
use App\Http\Controllers\Api\MembershipPlanChanges\PreviewMembershipPlanChange;
use App\Http\Controllers\Api\MembershipPlanChanges\RemoveMembershipPlanChange;
use App\Http\Middleware\AlsoAsks;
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

Route::post('/memberships/{membershipId}/planChanges', [ChangeMembershipPlan::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipPlanChange', alsoFor: [Relationship::Own, Relationship::Payer]), AlsoAsks::using('members.membership.create', 'money.invoice.pay', 'money.refundOrder.create'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    // notFound is the charger's, for a payer merged away while the charge was on its way.
    // refundUnderWay, refundTooLarge, paymentDisputed and partRefundNotOffered are the refund's, for a move down made now (PAY-41).
    // priceChanged: what the change would charge is not expectedTotal (PAY-16).
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded, RefusalCode::NotRenewing, RefusalCode::NotInGoodStanding, RefusalCode::PlanChangeWaiting, RefusalCode::UnknownReference, RefusalCode::StillDependedOn, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NotFound, RefusalCode::RefundUnderWay, RefusalCode::RefundTooLarge, RefusalCode::PaymentDisputed, RefusalCode::PartRefundNotOffered, RefusalCode::Unavailable, RefusalCode::PriceChanged, RefusalCode::TermNotStarted),
    KeepIdempotency::class,
    // A repeat sent without a key would change the plan, and charge for it, twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(202),
    RequireIfMatch::of('membershipId'),
]);
// Changing plan (MEM-7, PAY-38 to PAY-44, D306): the payer moves up, or an admin acting for them moves up or
// down, and the admin alone is asked a recent reauthentication to make the change. A move down made now that
// refunds anything to a payment method asks the permission to refund a payment and a recent reauthentication,
// of an admin moving their own membership as well, which the operation asks itself. A move down is refused
// permissionMissing to a caller who may not change another person's membership. A change waiting is removed
// by whoever may ask for one. Another adult on the account reaches none of it, and is refused (PRM-15).
Route::post('/memberships/{membershipId}/planChanges/preview', [PreviewMembershipPlanChange::class, '__invoke'])->middleware([
    CheckPermission::preview('changeMembershipPlan', alsoFor: [Relationship::Own, Relationship::Payer], addressesPerson: [VisibilityClass::Account]), AlsoAsks::using('members.membership.create', 'money.invoice.pay', 'money.refundOrder.create'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded, RefusalCode::NotRenewing, RefusalCode::NotInGoodStanding, RefusalCode::PlanChangeWaiting, RefusalCode::UnknownReference, RefusalCode::StillDependedOn, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::TermNotStarted),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::delete('/memberships/{membershipId}/planChanges/{planChangeId}', [RemoveMembershipPlanChange::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipPlanChange', alsoFor: [Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded, RefusalCode::PaymentUnderWay),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
