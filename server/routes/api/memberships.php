<?php

/*
 * The operations of the memberships tag (docs/design.md MEM-3, MEM-6, MEM-9, MEM-11, PAY-26, PRM-15, D175): plans,
 * memberships with their standing derived when read, an admin's assignment without charge and its end, an admin's free months (PAY-73), a
 * membership canceled and kept, a change of its plan previewed, made and removed (MEM-7), a plan's other people added, invited and taken off (MEM-2), and joining online. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Memberships\AcceptMembershipInvitation;
use App\Http\Controllers\Api\Memberships\AddMembershipPerson;
use App\Http\Controllers\Api\Memberships\AssignMembership;
use App\Http\Controllers\Api\Memberships\CancelMembership;
use App\Http\Controllers\Api\Memberships\CancelMembershipInvitation;
use App\Http\Controllers\Api\Memberships\ChangeMembershipPlan;
use App\Http\Controllers\Api\Memberships\ChangePlan;
use App\Http\Controllers\Api\Memberships\CreatePlan;
use App\Http\Controllers\Api\Memberships\DeclineMembershipInvitation;
use App\Http\Controllers\Api\Memberships\EndMembership;
use App\Http\Controllers\Api\Memberships\GiveFreeMonths;
use App\Http\Controllers\Api\Memberships\ListFreeMonthGrants;
use App\Http\Controllers\Api\Memberships\ListMemberships;
use App\Http\Controllers\Api\Memberships\ListPersonMemberships;
use App\Http\Controllers\Api\Memberships\ListPlans;
use App\Http\Controllers\Api\Memberships\PreviewMembershipPlanChange;
use App\Http\Controllers\Api\Memberships\ReactivateMembership;
use App\Http\Controllers\Api\Memberships\ReadHousehold;
use App\Http\Controllers\Api\Memberships\ReadMembership;
use App\Http\Controllers\Api\Memberships\ReadMembershipInvitation;
use App\Http\Controllers\Api\Memberships\ReadMembershipNeighbors;
use App\Http\Controllers\Api\Memberships\ReadPlan;
use App\Http\Controllers\Api\Memberships\ReadPlanNeighbors;
use App\Http\Controllers\Api\Memberships\RemoveMembershipPerson;
use App\Http\Controllers\Api\Memberships\RemoveMembershipPlanChange;
use App\Http\Controllers\Api\Memberships\RevokeFreeMonthGrant;
use App\Http\Controllers\Api\Memberships\SendMembershipPersonSetUpLink;
use App\Http\Controllers\Api\Memberships\StartMembershipPurchase;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Support\Joining\JoiningSettings;
use Illuminate\Support\Facades\Route;

// One list for every audience (R581): a caller without members.plan.view is given the plans joined online.
Route::get('/plans', [ListPlans::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('members.plan.view'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
// A plan's facts, the areas it grants and its weekly hours among them (ACC-16), are made and changed by
// whoever may change a plan.
Route::post('/plans', [CreatePlan::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// One read for every audience (R581): a caller without members.plan.view is refused a plan not joined online,
// naming that permission.
Route::get('/plans/{planId}', [ReadPlan::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('members.plan.view'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
// A plan's place in the list of plans, read as the list is: the plan the path names refused as reading it refuses
// it, and only the plans the list gives the caller beside it (ADM-1). The list takes no filter.
Route::get('/plans/{planId}/neighbors', [ReadPlanNeighbors::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('members.plan.view'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
// Joining online (MEM-4, D224). Public: a visitor with no record calls it, and a person on record, signed in
// or on a screen handed over to them, is the buyer and is asked members.joining.mine.create for their own record by
// the operation. Every call is counted against the caller by a setting of its own, whatever it answers, so
// one caller tries few addresses; the email typed is counted by the operation, under the count every mail
// to a typed address shares (SEC-14).
Route::post('/plans/{planId}/purchases', [StartMembershipPurchase::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('members.plan.view', AlsoAsks::builtIn('members.joining.mine.create', Relationship::Own, Relationship::ScopeSubject)),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    CountTarget::caller(JoiningSettings::PURCHASES_PER_MINUTE),
    DeclareRefusals::using(RefusalCode::AccountExists, RefusalCode::AlreadyMember, RefusalCode::GuardianNeeded, RefusalCode::StillDependedOn, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NotFound, RefusalCode::PermissionMissing, RefusalCode::PaymentUnderWay),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::patch('/plans/{planId}', [ChangePlan::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::StillDependedOn, RefusalCode::UnknownReference),
    RequireIfMatch::of('planId'),
]);
Route::get('/memberships', [ListMemberships::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/memberships', [AssignMembership::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    // A person whose name or account the caller may not see is unknownReference, as one not on file, before
    // anything is written (R129); notFound is the answer writer's, for an answer it may not give.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::AlreadyMember, RefusalCode::StillDependedOn, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NotFound, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // One to be paid raises an invoice, which a repeat sent without a key would raise twice (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/memberships/{membershipId}', [ReadMembership::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A membership's place in the list of memberships, read as the list is; one whose holder the caller may not
// name is refused, as an id that names nothing is (R129).
Route::get('/memberships/{membershipId}/neighbors', [ReadMembershipNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membership', namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/memberships/{membershipId}/end', [EndMembership::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::EndOnlyEarlier),
    RequireIfMatch::of('membershipId'),
]);
// Free months (PAY-73): an admin gives a membership months its renewals are charged nothing for, with a reason
// written for the member, and takes back a grant none of whose months is used. Nobody gives their own
// membership free months. Its payer and holder list them, and an admin who reads memberships does.
Route::post('/memberships/{membershipId}/freeMonthGrants', [GiveFreeMonths::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::MembershipEnded, RefusalCode::NotRenewing, RefusalCode::OwnRecord),
    KeepIdempotency::class,
    // A repeat sent without a key would give the months twice.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A membership whose holder the caller may not name is refused, as an id that names nothing is (R129).
Route::get('/memberships/{membershipId}/freeMonthGrants', [ListFreeMonthGrants::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::delete('/freeMonthGrants/{freeMonthGrantId}', [RevokeFreeMonthGrant::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FreeMonthsUsed, RefusalCode::Unavailable),
    RequireIfMatch::of('freeMonthGrantId'),
]);
// Canceling and keeping a membership (MEM-9): its payer, or an admin acting for them, who alone is asked a
// recent reauthentication. Another adult on the account reaches it not, and is refused (PRM-15).
Route::post('/memberships/{membershipId}/cancel', [CancelMembership::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded, RefusalCode::NotRenewing, RefusalCode::Unavailable),
    RequireIfMatch::of('membershipId'),
]);
Route::post('/memberships/{membershipId}/reactivate', [ReactivateMembership::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded),
    RequireIfMatch::of('membershipId'),
]);
// Changing plan (MEM-7, PAY-38 to PAY-44, D306): the payer moves up, or an admin acting for them moves up or
// down, and the admin alone is asked a recent reauthentication to make the change. A move down made now that
// refunds anything to a payment method asks the permission to refund a payment and a recent reauthentication,
// of an admin moving their own membership as well, which the operation asks itself. A move down is refused
// permissionMissing to a caller who may not change another person's membership. A change waiting is removed
// by whoever may ask for one. Another adult on the account reaches none of it, and is refused (PRM-15).
Route::post('/memberships/{membershipId}/planChanges/preview', [PreviewMembershipPlanChange::class, '__invoke'])->middleware([
    CheckPermission::preview('changeMembershipPlan', alsoFor: [Relationship::Own, Relationship::Payer], namingPerson: []), AlsoAsks::using('members.membership.create', 'money.invoice.pay', 'money.refundOrder.create'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded, RefusalCode::NotRenewing, RefusalCode::NotInGoodStanding, RefusalCode::PlanChangeWaiting, RefusalCode::UnknownReference, RefusalCode::StillDependedOn, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/memberships/{membershipId}/planChanges', [ChangeMembershipPlan::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipPlanChange', alsoFor: [Relationship::Own, Relationship::Payer]), AlsoAsks::using('members.membership.create', 'money.invoice.pay', 'money.refundOrder.create'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    // notFound is the charger's, for a payer merged away while the charge was on its way.
    // refundUnderWay, refundTooLarge, paymentDisputed and partRefundNotOffered are the refund's, for a move down made now (PAY-41).
    // priceChanged: what the change would charge is not expectedTotal (PAY-16).
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded, RefusalCode::NotRenewing, RefusalCode::NotInGoodStanding, RefusalCode::PlanChangeWaiting, RefusalCode::UnknownReference, RefusalCode::StillDependedOn, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NotFound, RefusalCode::RefundUnderWay, RefusalCode::RefundTooLarge, RefusalCode::PaymentDisputed, RefusalCode::PartRefundNotOffered, RefusalCode::Unavailable, RefusalCode::PriceChanged),
    KeepIdempotency::class,
    // A repeat sent without a key would change the plan, and charge for it, twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
    RequireIfMatch::of('membershipId'),
]);
Route::delete('/memberships/{membershipId}/planChanges/{planChangeId}', [RemoveMembershipPlanChange::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipPlanChange', alsoFor: [Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded, RefusalCode::PaymentUnderWay),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// A plan's other people (MEM-2, D271): its payer, or an admin acting for them, who alone is asked a recent
// reauthentication, adds a child, invites an adult, asks for a set-up link again and takes a person off.
// Another adult on the account reaches none of it, and is refused (PRM-15). An address typed is
// counted against its own limit by the operation, under the count every mail to a typed address shares (SEC-14).
Route::post('/memberships/{membershipId}/people', [AddMembershipPerson::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipPerson', alsoFor: [Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded, RefusalCode::AgeBandUnknown, RefusalCode::HouseholdFull, RefusalCode::HouseholdConflict, RefusalCode::GuardianNotAdult, RefusalCode::OverLimit, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::delete('/memberships/{membershipId}/people/{personId}', [RemoveMembershipPerson::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipPerson', alsoFor: [Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    // notFound is for a person who is not on the plan, answered as one not on file.
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::NotFound, RefusalCode::StillDependedOn),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::post('/memberships/{membershipId}/people/{personId}/sendSetUpLink', [SendMembershipPersonSetUpLink::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipPerson', action: 'create', alsoFor: [Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded, RefusalCode::NotFound, RefusalCode::OverLimit),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::delete('/membershipInvitations/{membershipInvitationId}', [CancelMembershipInvitation::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Payer], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere),
    RequireIfMatch::of('membershipInvitationId'),
]);
// An invitation's link reaches that one invitation: read, and accepted or declined once (SEC-32).
Route::get('/membershipInvitations/{membershipInvitationId}', [ReadMembershipInvitation::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::ScopeSubject], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::MembershipInvitationLink),
]);
Route::post('/membershipInvitations/{membershipInvitationId}/accept', [AcceptMembershipInvitation::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::ScopeSubject], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::MembershipInvitationLink),
    // paymentUnderWay and refundUnderWay hold the accept while the person's own membership's money moves; refundTooLarge,
    // paymentDisputed, partRefundNotOffered, pluginNotOffered and notFound are the refund's of what is left of it (MEM-2, PAY-41).
    DeclareRefusals::using(RefusalCode::LinkRefused, RefusalCode::AgeBandMismatch, RefusalCode::DateOfBirthConflict, RefusalCode::HouseholdConflict, RefusalCode::AlreadyMember, RefusalCode::HouseholdFull, RefusalCode::MembershipEnded, RefusalCode::InChargeElsewhere, RefusalCode::PaymentUnderWay, RefusalCode::RefundUnderWay, RefusalCode::RefundTooLarge, RefusalCode::PaymentDisputed, RefusalCode::PartRefundNotOffered, RefusalCode::PluginNotOffered, RefusalCode::NotFound),
    RequireIfMatch::of('membershipInvitationId'),
]);
Route::post('/membershipInvitations/{membershipInvitationId}/decline', [DeclineMembershipInvitation::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::ScopeSubject], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::MembershipInvitationLink),
    DeclareRefusals::using(RefusalCode::LinkRefused, RefusalCode::MembershipEnded, RefusalCode::InChargeElsewhere, RefusalCode::NotFound),
    RequireIfMatch::of('membershipInvitationId'),
]);
// A person whose name the caller may not see is refused, as an id that names nobody is (R129).
Route::get('/people/{personId}/memberships', [ListPersonMemberships::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/households/{householdId}', [ReadHousehold::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membership', alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
