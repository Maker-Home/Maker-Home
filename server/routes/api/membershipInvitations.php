<?php

/*
 * The operations of the membership invitations tag (docs/design.md MEM-2): an invitation to a plan read,
 * accepted or declined by the person invited, and withdrawn before it is taken up. Loaded under /api/v1 in the
 * api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\MembershipInvitations\AcceptMembershipInvitation;
use App\Http\Controllers\Api\MembershipInvitations\CancelMembershipInvitation;
use App\Http\Controllers\Api\MembershipInvitations\DeclineMembershipInvitation;
use App\Http\Controllers\Api\MembershipInvitations\ReadMembershipInvitation;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::delete('/membershipInvitations/{membershipInvitationId}', [CancelMembershipInvitation::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere),
    RequireIfMatch::of('membershipInvitationId'),
]);
// An invitation's link reaches that one invitation: read, and accepted or declined once (SEC-32).
Route::get('/membershipInvitations/{membershipInvitationId}', [ReadMembershipInvitation::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::MembershipInvitationLink),
]);
Route::post('/membershipInvitations/{membershipInvitationId}/accept', [AcceptMembershipInvitation::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::MembershipInvitationLink),
    // paymentUnderWay and refundUnderWay hold the accept while the person's own membership's money moves; refundTooLarge,
    // paymentDisputed, partRefundNotOffered, pluginNotOffered and notFound are the refund's of what is left of it (MEM-2, PAY-41).
    DeclareRefusals::using(RefusalCode::LinkRefused, RefusalCode::AgeBandMismatch, RefusalCode::DateOfBirthConflict, RefusalCode::HouseholdConflict, RefusalCode::AlreadyMember, RefusalCode::HouseholdFull, RefusalCode::MembershipEnded, RefusalCode::InChargeElsewhere, RefusalCode::PaymentUnderWay, RefusalCode::RefundUnderWay, RefusalCode::RefundTooLarge, RefusalCode::PaymentDisputed, RefusalCode::PartRefundNotOffered, RefusalCode::PluginNotOffered, RefusalCode::NotFound, RefusalCode::TermNotStarted),
    RequireIfMatch::of('membershipInvitationId'),
]);
Route::post('/membershipInvitations/{membershipInvitationId}/decline', [DeclineMembershipInvitation::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::MembershipInvitationLink),
    DeclareRefusals::using(RefusalCode::LinkRefused, RefusalCode::MembershipEnded, RefusalCode::InChargeElsewhere, RefusalCode::NotFound),
    RequireIfMatch::of('membershipInvitationId'),
]);
