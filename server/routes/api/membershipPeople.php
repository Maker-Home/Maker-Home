<?php

/*
 * The operations of the membership people tag (docs/design.md MEM-2): a plan's other people added, sent the link
 * that sets them up, and taken off. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\MembershipPeople\AddMembershipPerson;
use App\Http\Controllers\Api\MembershipPeople\RemoveMembershipPerson;
use App\Http\Controllers\Api\MembershipPeople\SendMembershipPersonSetUpLink;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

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
