<?php

/*
 * The operations of the memberships tag (MEM-3, MEM-6, MEM-9, MEM-11, PAY-26, PRM-15): plans, memberships
 * with their standing derived when read, an admin's assignment without charge and its end, an admin's free
 * months (PAY-73), a membership canceled and kept, and joining online.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Memberships\AssignMembership;
use App\Http\Controllers\Api\Memberships\CancelMembership;
use App\Http\Controllers\Api\Memberships\ChangePlan;
use App\Http\Controllers\Api\Memberships\CreatePlan;
use App\Http\Controllers\Api\Memberships\EndMembership;
use App\Http\Controllers\Api\Memberships\GiveFreeMonths;
use App\Http\Controllers\Api\Memberships\ListFreeMonthGrants;
use App\Http\Controllers\Api\Memberships\ListMembershipInvitations;
use App\Http\Controllers\Api\Memberships\ListMemberships;
use App\Http\Controllers\Api\Memberships\ListPersonMemberships;
use App\Http\Controllers\Api\Memberships\ListPlans;
use App\Http\Controllers\Api\Memberships\ReactivateMembership;
use App\Http\Controllers\Api\Memberships\ReadHousehold;
use App\Http\Controllers\Api\Memberships\ReadMembership;
use App\Http\Controllers\Api\Memberships\ReadMembershipNeighbors;
use App\Http\Controllers\Api\Memberships\ReadPlan;
use App\Http\Controllers\Api\Memberships\ReadPlanNeighbors;
use App\Http\Controllers\Api\Memberships\RevokeFreeMonthGrant;
use App\Http\Controllers\Api\Memberships\StartMembershipPurchase;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use App\Support\Joining\JoiningSettings;
use Illuminate\Support\Facades\Route;

// One list for every audience (API-25): a caller without members.plan.view is given the plans joined online.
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
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::ProgramGrantsNothing),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// One read for every audience (API-25): a caller without members.plan.view is refused a plan not joined online,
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
// Joining online (MEM-4). Public: a visitor with no record calls it, and a person on record, signed in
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
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::patch('/plans/{planId}', [ChangePlan::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::StillDependedOn, RefusalCode::UnknownReference, RefusalCode::ProgramGrantsNothing),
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
    // A person the caller does not reach, or whose account they may not see, is unknownReference, as one not on file, before
    // anything is written (SEC-10); notFound is the answer writer's, for an answer it may not give.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::AlreadyMember, RefusalCode::StillDependedOn, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NotFound, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // One to be paid raises an invoice, which a repeat sent without a key would raise twice (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/memberships/{membershipId}', [ReadMembership::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A plan's invitations, read by whoever may add people to it: its payer, or an admin acting for them, shown the holder's
// account class, which the operation asks of the holder the membership names (MEM-2).
Route::get('/memberships/{membershipId}/invitations', [ListMembershipInvitations::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membership', action: 'addPerson', alsoFor: [Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/memberships/{membershipId}/neighbors', [ReadMembershipNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membership'),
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
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/memberships/{membershipId}/freeMonthGrants', [ListFreeMonthGrants::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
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
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::MembershipEnded, RefusalCode::NotRenewing, RefusalCode::PaymentDisputed, RefusalCode::RefundUnderWay, RefusalCode::Unavailable),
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
// A person the caller may not read is refused, as an id that names nobody is (SEC-10).
Route::get('/people/{personId}/memberships', [ListPersonMemberships::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], addressesPerson: []),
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
