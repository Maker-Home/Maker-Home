<?php

/*
 * The operations of the certifications tag (docs/design.md CERT-1, CERT-4, CERT-6, CERT-7, CERT-9,
 * CERT-13, PRM-5): the certifications as admins define them, who holds each and where each holding stands,
 * granting by hand and revoking. An area's steward keeps the certifications managed from their own area and
 * every area inside it, and an instructor for their own classes sees, grants and revokes those their
 * course grants or refreshes. What a certification carries is set by a system admin alone, as is how long
 * one that carries permissions lasts and how it is earned (PRM-3, PRM-7). A certification carries documents, and
 * its steward writes one for it (CNT-7), and names what a person must have before it is granted to them, which
 * whoever may grant it reads for a person (CERT-15). Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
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
use App\Http\Controllers\Api\Certifications\ListPersonRequirements;
use App\Http\Controllers\Api\Certifications\PreviewCertificationPermissions;
use App\Http\Controllers\Api\Certifications\ReadCertification;
use App\Http\Controllers\Api\Certifications\ReadCertificationHolding;
use App\Http\Controllers\Api\Certifications\RevokeCertificationHolding;
use App\Http\Controllers\Api\Certifications\SetCertificationPermissions;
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
$manage = [CheckPermission::using(Permission::CertificationsCertificationManage), ...$admin];

Route::get('/certifications', [ListCertifications::class, '__invoke'])->middleware([CheckPermission::eachRecord(Permission::CertificationsCertificationView), ...$admin]);
Route::post('/certifications', [CreateCertification::class, '__invoke'])->middleware([
    CheckPermission::eachRecord(Permission::CertificationsCertificationManage),
    ...$admin,
    DeclareRefusals::using(RefusalCode::UnknownReference),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/certifications/{certificationId}', [ReadCertification::class, '__invoke'])->middleware([CheckPermission::using(Permission::CertificationsCertificationView), ...$admin]);
Route::patch('/certifications/{certificationId}', [ChangeCertification::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::CertificationsCertificationManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::CertificationInUse, RefusalCode::LimitNotAllowed, RefusalCode::Unavailable),
    RequireIfMatch::of('certificationId'),
]);
// A steward writes a document for a certification they manage, which then goes with it (CNT-7).
Route::post('/certifications/{certificationId}/documents', [CreateCertificationDocument::class, '__invoke'])->middleware([
    ...$manage,
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A document sent twice by a person's hand is made once (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/certifications/{certificationId}', [DeleteCertification::class, '__invoke'])->middleware([...$manage, DeclareRefusals::using(RefusalCode::CertificationInUse), RequireIfMatch::of('certificationId')]);
Route::put('/certifications/{certificationId}/permissions', [SetCertificationPermissions::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemGlobalAdmin),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::GlobalAdminOnCertification, RefusalCode::LimitNotAllowed, RefusalCode::OwnRoles),
    KeepIdempotency::class,
    RequireIfMatch::of('certificationId'),
]);
Route::post('/certifications/{certificationId}/permissionsPreviews', [PreviewCertificationPermissions::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemGlobalAdmin),
    ...$admin,
    DeclareRefusals::using(RefusalCode::GlobalAdminOnCertification, RefusalCode::LimitNotAllowed, RefusalCode::OwnRoles),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);

Route::get('/certificationHoldings', [ListCertificationHoldings::class, '__invoke'])->middleware([CheckPermission::eachRecord(Permission::CertificationsHoldingView), ...$admin]);
Route::get('/certificationHoldings/{certificationHoldingId}', [ReadCertificationHolding::class, '__invoke'])->middleware([CheckPermission::namingPerson(Permission::CertificationsHoldingView), ...$holder]);
Route::get('/certificationHoldings/{certificationHoldingId}/grants', [ListCertificationGrants::class, '__invoke'])->middleware([CheckPermission::namingPerson(Permission::CertificationsHoldingView), ...$holder]);
Route::put('/certificationHoldings/{certificationHoldingId}/revocation', [RevokeCertificationHolding::class, '__invoke'])->middleware([CheckPermission::namingPerson(Permission::CertificationsHoldingRevoke), ...$admin, DeclareRefusals::using(RefusalCode::Unavailable), RequireIfMatch::of('certificationHoldingId')]);
// The person the path names is asked only that the caller sees their name: what the caller reaches of
// their holdings is the certification's, which the operation's own code asks (PRM-5).
Route::get('/people/{personId}/certificationHoldings', [ListPersonCertificationHoldings::class, '__invoke'])->middleware([CheckPermission::eachRecord(Permission::CertificationsHoldingView), ...$holder]);
// What certifications require of a person, and whether they meet each (CERT-15, MEM-22), read in two ways: naming
// the certifications, by whoever may grant each to the person; naming none, what the onboarding tool grants, by
// whoever may act on the person in one of its steps. The person is asked only that the caller sees them, and the
// operation's own code asks the rest. A narrowed personal token is admitted by the members' entries or by the
// admin work, which granting asks, so one of the certifications without the admin work is refused here, and each
// way asks its own of the token's choice.
Route::get('/people/{personId}/requirements', [ListPersonRequirements::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersPersonView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::RolePowers),
    DeclareRefusals::using(RefusalCode::UnknownReference),
]);
Route::post('/people/{personId}/certificationHoldings', [GrantCertification::class, '__invoke'])->middleware([
    CheckPermission::eachRecord(Permission::CertificationsHoldingGrant),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NotGrantedByHand, RefusalCode::RequirementsNotMet, RefusalCode::CertificationHeld, RefusalCode::RenewalMethodNotAllowed, RefusalCode::PermissionNotHeld, RefusalCode::OwnRecord, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
