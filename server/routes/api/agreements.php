<?php

/*
 * The operations of the agreements tag (docs/design.md AGR-1, AGR-2, AGR-3, AGR-5, AGR-7, AGR-8, CNT-7):
 * an agreement is a document that must be signed, made, read and given a new version through the
 * documents' operations; here, where a person stands in each; a signature, by the person, on a screen handed over
 * to them, or by a guardian for a child; and a signature on paper, recorded by an admin with its scan.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Agreements\ListPersonAgreements;
use App\Http\Controllers\Api\Agreements\ReadSignatureScan;
use App\Http\Controllers\Api\Agreements\RecordPaperSignature;
use App\Http\Controllers\Api\Agreements\SetSignatureScan;
use App\Http\Controllers\Api\Agreements\SignAgreement;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/agreements', [ListPersonAgreements::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersAgreementView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/agreementSignatures', [SignAgreement::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersAgreementSign),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::HandOver),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::VersionNotCurrent, RefusalCode::GuardianNeeded, RefusalCode::AlreadySigned),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/people/{personId}/paperSignatures', [RecordPaperSignature::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersAgreementRecordPaper),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::GuardianNeeded, RefusalCode::AlreadySigned),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A scan is set once and never replaced, so a second is refused rather than kept in its place.
Route::put('/agreementSignatures/{agreementSignatureId}/scan', [SetSignatureScan::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersAgreementRecordPaper),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::ScanNotTaken, RefusalCode::Unavailable),
    RequireIfMatch::of('agreementSignatureId'),
]);
// A signature whose person's name the caller may not see is answered not found, as an id that names nothing.
Route::get('/agreementSignatures/{agreementSignatureId}/scan', [ReadSignatureScan::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersAgreementView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
