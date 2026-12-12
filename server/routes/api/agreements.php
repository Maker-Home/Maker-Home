<?php

/*
 * The operations of the agreements tag (docs/design.md AGR-1, AGR-2, AGR-3, AGR-5, AGR-7, AGR-8, CNT-7):
 * an agreement is a document that must be signed, made, read and given a new version through the
 * documents' operations; here, where a person stands in each; a signature, by the person, on a screen handed over
 * to them, or by a guardian for a child; a signature on paper, recorded by an admin with its scan; and the
 * requests for a signature on a person's page, shown as a code or emailed at onboarding, and listed for
 * them. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Agreements\CreatePersonSignatureRequest;
use App\Http\Controllers\Api\Agreements\ListPersonAgreements;
use App\Http\Controllers\Api\Agreements\ListPersonSignatureRequests;
use App\Http\Controllers\Api\Agreements\ReadSignatureScan;
use App\Http\Controllers\Api\Agreements\RecordPaperSignature;
use App\Http\Controllers\Api\Agreements\SetSignatureScan;
use App\Http\Controllers\Api\Agreements\SignAgreement;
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
Route::get('/people/{personId}/agreements', [ListPersonAgreements::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'agreementSignature', alsoFor: [Relationship::Guardian, Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/agreementSignatures', [SignAgreement::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Guardian, Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::HandOver),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::VersionNotCurrent, RefusalCode::AudienceExcludes, RefusalCode::GuardianNeeded, RefusalCode::AlreadySigned),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/people/{personId}/paperSignatures', [RecordPaperSignature::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::AudienceExcludes, RefusalCode::GuardianNeeded, RefusalCode::AlreadySigned),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A scan is set once and never replaced, so a second is refused rather than kept in its place.
Route::put('/agreementSignatures/{agreementSignatureId}/scan', [SetSignatureScan::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'agreementSignature'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::ScanNotTaken, RefusalCode::Unavailable),
    RequireIfMatch::of('agreementSignatureId'),
]);
// The scan holds the legal name as signed, so it is read with the person's contact details: a signature whose person's
// profile the caller may not see is answered as an id that names nothing.
Route::get('/agreementSignatures/{agreementSignatureId}/scan', [ReadSignatureScan::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'agreementSignature', alsoFor: [Relationship::Guardian, Relationship::Own], addressesPerson: [VisibilityClass::Profile]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
// Show a code to sign, or email the link, at onboarding, for a person to sign one agreement on their own
// phone: only a role gives the permission, no relationship does, and only a person signed in presses. A
// person the caller may not see is answered not found, as an id that names nobody (R129). An address typed
// is counted by the operation, as for a check-in's request (SEC-14).
Route::post('/people/{personId}/signatureRequests', [CreatePersonSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // noCredential: a key, which has no person behind the press. overLimit: the address typed, the person's
    // number of links for the agreement in a day, or the maker's in an hour.
    DeclareRefusals::using(RefusalCode::NoCredential, RefusalCode::UnknownReference, RefusalCode::AlreadySigned, RefusalCode::AgeNeeded, RefusalCode::EmailNeeded, RefusalCode::OverLimit, RefusalCode::Unavailable),
    // A press sent twice with one key makes one request and sends one link, and the secret the first answer gave stands (API-4).
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The requests made for a person at onboarding, to an admin who records paper signatures for them.
Route::get('/people/{personId}/signatureRequests', [ListPersonSignatureRequests::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
