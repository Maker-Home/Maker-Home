<?php

/*
 * The operations of the certifications tag (docs/design.md CERT-1, CERT-4, CERT-6, CERT-7, CERT-9,
 * CERT-13, PRM-5): the certifications as admins define them, who holds each and where each holding stands,
 * granting by hand and revoking. An area's steward keeps the certifications managed from their own area and
 * every area inside it, and an instructor for their own classes sees, grants and revokes those their
 * course grants or refreshes. What a certification carries is set by a system admin alone, as is how long
 * one that carries permissions lasts and how it is earned (PRM-3, PRM-7). A certification carries documents, and
 * its steward writes one for it (CNT-7), and names what a person must have before it is granted to them
 * (CERT-15). Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Certifications\ChangeCertification;
use App\Http\Controllers\Api\Certifications\CreateCertification;
use App\Http\Controllers\Api\Certifications\CreateCertificationDocument;
use App\Http\Controllers\Api\Certifications\DeleteCertification;
use App\Http\Controllers\Api\Certifications\GrantCertification;
use App\Http\Controllers\Api\Certifications\ListCertificationGrants;
use App\Http\Controllers\Api\Certifications\ListCertificationHoldings;
use App\Http\Controllers\Api\Certifications\ListCertifications;
use App\Http\Controllers\Api\Certifications\ListPersonCertificationHoldings;
use App\Http\Controllers\Api\Certifications\PreviewCertificationPermissions;
use App\Http\Controllers\Api\Certifications\ReadCertification;
use App\Http\Controllers\Api\Certifications\ReadCertificationHolding;
use App\Http\Controllers\Api\Certifications\ReadCertificationNeighbors;
use App\Http\Controllers\Api\Certifications\RevokeCertificationHolding;
use App\Http\Controllers\Api\Certifications\SetCertificationPermissions;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

$admin = [
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
// A person reads their own holdings, with a personal token too, so each read is counted as the person.
$holder = [
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$manage = static fn (string $permission): array => [$permission, ...$admin];

Route::get('/certifications', [ListCertifications::class, '__invoke'])->middleware([CheckPermission::byPath(eachRecord: true), ...$admin]);
Route::post('/certifications', [CreateCertification::class, '__invoke'])->middleware([
    CheckPermission::byPath(eachRecord: true),
    ...$admin,
    DeclareRefusals::using(RefusalCode::UnknownReference),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/certifications/{certificationId}', [ReadCertification::class, '__invoke'])->middleware([CheckPermission::byPath(), ...$admin]);
// A certification's place in the list of certifications, read as the list is, under its permission, its search and
// its filters: one a caller limited to an area or a course does not reach is never a neighbor, and the one the path
// names is refused as reading it is, as an id that names nothing is (ADM-1, PRM-5).
Route::get('/certifications/{certificationId}/neighbors', [ReadCertificationNeighbors::class, '__invoke'])->middleware([CheckPermission::byPath(resource: 'certification'), ...$admin]);
Route::patch('/certifications/{certificationId}', [ChangeCertification::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::CertificationInUse, RefusalCode::LimitNotAllowed, RefusalCode::Unavailable),
    RequireIfMatch::of('certificationId'),
]);
// A steward writes a document for a certification they manage, which then goes with it (CNT-7).
Route::post('/certifications/{certificationId}/documents', [CreateCertificationDocument::class, '__invoke'])->middleware([
    ...$manage(CheckPermission::byPath(resource: 'certificationDocument')),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A document sent twice by a person's hand is made once (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/certifications/{certificationId}', [DeleteCertification::class, '__invoke'])->middleware([...$manage(CheckPermission::byPath()), DeclareRefusals::using(RefusalCode::CertificationInUse), RequireIfMatch::of('certificationId')]);
Route::put('/certifications/{certificationId}/permissions', [SetCertificationPermissions::class, '__invoke'])->middleware([
    CheckPermission::allPermissions(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::GlobalAdminOnCertification, RefusalCode::LimitNotAllowed, RefusalCode::OwnRoles),
    KeepIdempotency::class,
    RequireIfMatch::of('certificationId'),
]);
Route::post('/certifications/{certificationId}/permissions/preview', [PreviewCertificationPermissions::class, '__invoke'])->middleware([
    CheckPermission::allPermissions(),
    ...$admin,
    DeclareRefusals::using(RefusalCode::GlobalAdminOnCertification, RefusalCode::LimitNotAllowed, RefusalCode::OwnRoles),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);

Route::get('/certificationHoldings', [ListCertificationHoldings::class, '__invoke'])->middleware([CheckPermission::byPath(eachRecord: true), AlsoAsks::using('certifications.certificationHolding.mine.view', 'system.role.view', 'system.role.mine.view'), ...$admin]);
Route::get('/certificationHoldings/{certificationHoldingId}', [ReadCertificationHolding::class, '__invoke'])->middleware([CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own], namingPerson: []), ...$holder]);
Route::get('/certificationHoldings/{certificationHoldingId}/grants', [ListCertificationGrants::class, '__invoke'])->middleware([CheckPermission::byPath(resource: 'certificationHolding', alsoFor: [Relationship::HouseholdAdult, Relationship::Own], namingPerson: []), ...$holder]);
Route::post('/certificationHoldings/{certificationHoldingId}/revoke', [RevokeCertificationHolding::class, '__invoke'])->middleware([CheckPermission::byPath(namingPerson: []), ...$admin, DeclareRefusals::using(RefusalCode::Unavailable), RequireIfMatch::of('certificationHoldingId')]);
// The person the path names is asked only that the caller sees their name: what the caller reaches of
// their holdings is the certification's, which the operation's own code asks (PRM-5).
Route::get('/people/{personId}/certificationHoldings', [ListPersonCertificationHoldings::class, '__invoke'])->middleware([CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own], eachRecord: true), ...$holder]);
Route::post('/people/{personId}/certificationHoldings', [GrantCertification::class, '__invoke'])->middleware([
    CheckPermission::byPath(eachRecord: true),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NotGrantedByHand, RefusalCode::RequirementsNotMet, RefusalCode::CertificationHeld, RefusalCode::RenewalMethodNotAllowed, RefusalCode::PermissionNotHeld, RefusalCode::OwnRecord, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
