<?php

/*
 * The operations of the grace extensions tag (docs/design.md PAY-21 to PAY-26): an admin's extension of a
 * membership's grace, and its end. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\GraceExtensions\ClearGraceExtension;
use App\Http\Controllers\Api\GraceExtensions\ExtendGrace;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// Extending the grace of one membership (PAY-26): an admin working a case of a failed payment moves the day
// it lapses, with a reason, and names themselves or the key on it; a clearing puts the plan's grace back.
Route::put('/memberships/{membershipId}/graceExtension', [ExtendGrace::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::MembershipEnded, RefusalCode::NotInGrace, RefusalCode::OwnRecord, RefusalCode::Unavailable),
    RequireIfMatch::of('membershipId'),
]);
Route::delete('/memberships/{membershipId}/graceExtension', [ClearGraceExtension::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NoGraceExtension, RefusalCode::MembershipEnded, RefusalCode::OwnRecord, RefusalCode::Unavailable),
    RequireIfMatch::of('membershipId'),
]);
