<?php

/*
 * The operations of the claims tag (docs/design.md MIG-4, W-72): where each person the move brought
 * stands in claiming their record, a run of invitations in order of need, and one invitation to one
 * person. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Claims\ListClaimStates;
use App\Http\Controllers\Api\Claims\SendClaimInvitation;
use App\Http\Controllers\Api\Claims\StartClaimInvitationRun;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

Route::get('/claimStates', [ListClaimStates::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersClaimView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Sending to many people at once asks a recent reauthentication, and is made once however often it is sent.
Route::post('/claimInvitationRuns', [StartClaimInvitationRun::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersClaimInvite),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
]);
// The answer is the person's own record, so a person the caller may not be given is not found (R129).
Route::post('/people/{personId}/claimInvitations', [SendClaimInvitation::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersClaimInvite),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ClaimInvitationRefused),
    KeepIdempotency::class,
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
]);
