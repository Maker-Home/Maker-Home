<?php

/*
 * The operations of the proofs tag (docs/design.md MEM-23): the types of proof for a lower price the
 * organization names, and a person's proofs recorded, ended and listed.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Proofs\ChangeProofType;
use App\Http\Controllers\Api\Proofs\CreateProofType;
use App\Http\Controllers\Api\Proofs\EndProof;
use App\Http\Controllers\Api\Proofs\ListPersonProofs;
use App\Http\Controllers\Api\Proofs\ListProofTypes;
use App\Http\Controllers\Api\Proofs\ReadProofType;
use App\Http\Controllers\Api\Proofs\RecordProof;
use App\Http\Controllers\Api\Proofs\RetireProofType;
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

$manage = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/proofTypes', [ListProofTypes::class, '__invoke'])->middleware($manage);
Route::post('/proofTypes', [CreateProofType::class, '__invoke'])->middleware([
    ...$manage,
    DeclareRefusals::using(RefusalCode::NameTaken),
    KeepIdempotency::class,
    // A type named by an admin's hand is made once, however often the call is sent (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/proofTypes/{proofTypeId}', [ReadProofType::class, '__invoke'])->middleware($manage);
Route::patch('/proofTypes/{proofTypeId}', [ChangeProofType::class, '__invoke'])->middleware([...$manage, DeclareRefusals::using(RefusalCode::NameTaken), RequireIfMatch::of('proofTypeId')]);
// Retiring is the type's delete: a retired type is kept for the proofs and discounts that name it.
Route::delete('/proofTypes/{proofTypeId}', [RetireProofType::class, '__invoke'])->middleware([...$manage, DeclareRefusals::using(RefusalCode::AlreadyRetired), RequireIfMatch::of('proofTypeId')]);

// A person the caller does not reach by the view of people or a relationship is answered not found, as an id that names nobody (R129).
// A person lists their own, without who recorded or ended each, or why.
Route::get('/people/{personId}/proofs', [ListPersonProofs::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Nobody records their own, so nobody gives themselves a lower price. A repeat with the same key answers the first proof.
Route::post('/people/{personId}/proofs', [RecordProof::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::UnknownReference),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/people/{personId}/proofs/{proofId}/end', [EndProof::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AlreadyEnded),
    RequireIfMatch::of('proofId'),
]);
