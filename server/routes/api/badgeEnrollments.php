<?php

/*
 * The operations of the badge enrollments tag (docs/design.md ACC-5, ACC-26, ACC-28, POR-5): a person's
 * phones enrolled for the badge, enrolled by the person alone, listed without their keys, and revoked one
 * by one. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Badges\EnrollBadge;
use App\Http\Controllers\Api\Badges\ListBadgeEnrollments;
use App\Http\Controllers\Api\Badges\RevokeBadgeEnrollment;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// A person the caller does not reach by the view of people or a relationship is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/badgeEnrollments', [ListBadgeEnrollments::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The person's own alone, from a sign-in session, with no reauthentication (ACC-26, D116). A repeat with
// the same key answers the first enrollment; one without would be refused as a key taken.
Route::post('/people/{personId}/badgeEnrollments', [EnrollBadge::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::BadgeEnrollmentLimitReached, RefusalCode::PublicKeyTaken),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// Only a caller revoking another person's enrollment is asked a recent reauthentication.
Route::delete('/people/{personId}/badgeEnrollments/{badgeEnrollmentId}', [RevokeBadgeEnrollment::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
