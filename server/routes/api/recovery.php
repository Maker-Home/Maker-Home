<?php

/*
 * The operations of the recovery tag (docs/design.md PAY-21 to PAY-26, PAY-35, SEC-32): a case of a
 * failed payment, read by its payer or through the link its messages carry, and closed by an admin; the
 * cases across people, and what admins do to follow one through: its notes and logged contacts, its
 * messages, a hold and a reminder; the cases a person pays for; and an admin's extension of a membership's grace,
 * which is recovery's work. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Recovery\AddRecoveryCaseNote;
use App\Http\Controllers\Api\Recovery\ClearGraceExtension;
use App\Http\Controllers\Api\Recovery\CloseRecoveryCase;
use App\Http\Controllers\Api\Recovery\ExtendGrace;
use App\Http\Controllers\Api\Recovery\HoldRecoveryCase;
use App\Http\Controllers\Api\Recovery\ListPersonRecoveryCases;
use App\Http\Controllers\Api\Recovery\ListRecoveryCaseMessages;
use App\Http\Controllers\Api\Recovery\ListRecoveryCaseNotes;
use App\Http\Controllers\Api\Recovery\ListRecoveryCases;
use App\Http\Controllers\Api\Recovery\ReadRecoveryCase;
use App\Http\Controllers\Api\Recovery\ReadRecoveryCaseNeighbors;
use App\Http\Controllers\Api\Recovery\ReleaseRecoveryCase;
use App\Http\Controllers\Api\Recovery\SendRecoveryCaseReminder;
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

Route::get('/recoveryCases/{recoveryCaseId}', [ReadRecoveryCase::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    // The page a case's link opens reads the case with the link's token, held to that case (SEC-32).
    CheckScope::using(TokenScope::Everything, TokenScope::PayLink),
]);
// Closing names the admin who closes it, and moves no money; a case closed already answers as it stands.
Route::post('/recoveryCases/{recoveryCaseId}/close', [CloseRecoveryCase::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CaseNotOpen, RefusalCode::Unavailable),
    RequireIfMatch::of('recoveryCaseId'),
]);
// Every case names its payer whole with their money, so the list is refused to a caller who may not see everyone's (R129).
Route::get('/recoveryCases', [ListRecoveryCases::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A case's place in the list of cases, read as the list is: under its permission, only to a caller who sees
// every payer's money and name; one whose payer the caller may not be given is refused, as an id that names
// nothing is (ADM-1, R129).
Route::get('/recoveryCases/{recoveryCaseId}/neighbors', [ReadRecoveryCaseNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'recoveryCase', namingPerson: [VisibilityClass::Money, VisibilityClass::Name]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/recoveryCases/{recoveryCaseId}/notes', [ListRecoveryCaseNotes::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'recoveryCase', namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A note names the admin who writes it; a second press under the same key writes one note.
Route::post('/recoveryCases/{recoveryCaseId}/notes', [AddRecoveryCaseNote::class, '__invoke'])->middleware([
    CheckPermission::partOf('recoveryCase'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/recoveryCases/{recoveryCaseId}/messages', [ListRecoveryCaseMessages::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'recoveryCase', namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A hold names the admin who sets it, and is set again whole; a release starts the case's messages again.
Route::post('/recoveryCases/{recoveryCaseId}/hold', [HoldRecoveryCase::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CaseNotOpen, RefusalCode::Unavailable),
    RequireIfMatch::of('recoveryCaseId'),
]);
Route::post('/recoveryCases/{recoveryCaseId}/release', [ReleaseRecoveryCase::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CaseNotOpen, RefusalCode::Unavailable),
    RequireIfMatch::of('recoveryCaseId'),
]);
Route::post('/recoveryCases/{recoveryCaseId}/sendReminder', [SendRecoveryCaseReminder::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'edit'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CaseNotOpen),
    KeepIdempotency::class,
    // A repeat sent without a key would send the message again.
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// A person whose name and money the caller may not see is refused, as an id that names nobody is (R129).
Route::get('/people/{personId}/recoveryCases', [ListPersonRecoveryCases::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::ScopeSubject], namingPerson: [VisibilityClass::Money, VisibilityClass::Name]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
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
