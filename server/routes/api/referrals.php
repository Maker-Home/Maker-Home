<?php

/*
 * The operations of the referrals tag (docs/design.md REF-1 to REF-4, SEC-10): a person's referral code,
 * made when they ask for it, and the referrals: those a person made, every one, and one. A member in good
 * standing or grace gets their own code and lists their own referrals, and another person's id is answered
 * as one that names nobody; a role or a key that carries the permission by name reaches anyone's. Every
 * referral, and one, are listed and read with the permission that lists every membership. Loaded under
 * /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Controllers\Api\Referrals\ListPersonReferrals;
use App\Http\Controllers\Api\Referrals\ListReferrals;
use App\Http\Controllers\Api\Referrals\ReadReferral;
use App\Http\Controllers\Api\Referrals\SetReferralCode;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// Good standing gives the permission for one's own record alone, which the permission function asks of the
// person the path names: another person is answered not found unless a role or a key gives it (SEC-10).
Route::put('/people/{personId}/referralCode', [SetReferralCode::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [BuiltInHolder::GoodStanding], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReferralsOff),
    // A repeat makes nothing and answers the same code, so there is nothing to be stale against.
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::get('/people/{personId}/referrals', [ListPersonReferrals::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'personReferral', alsoFor: [BuiltInHolder::GoodStanding], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/referrals', [ListReferrals::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/referrals/{referralId}', [ReadReferral::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
