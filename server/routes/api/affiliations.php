<?php

/*
 * The operations of the affiliations tag (docs/design.md MEM-23): the affiliation types for a lower price the
 * organization names, and a person's affiliations recorded, ended and listed.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Affiliations\ChangeAffiliationType;
use App\Http\Controllers\Api\Affiliations\CreateAffiliationType;
use App\Http\Controllers\Api\Affiliations\EndAffiliation;
use App\Http\Controllers\Api\Affiliations\ListAffiliationTypes;
use App\Http\Controllers\Api\Affiliations\ListPersonAffiliations;
use App\Http\Controllers\Api\Affiliations\ReadAffiliationType;
use App\Http\Controllers\Api\Affiliations\RecordAffiliation;
use App\Http\Controllers\Api\Affiliations\RetireAffiliationType;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

$manage = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/affiliationTypes', [ListAffiliationTypes::class, '__invoke'])->middleware($manage);
Route::post('/affiliationTypes', [CreateAffiliationType::class, '__invoke'])->middleware([
    ...$manage,
    DeclareRefusals::using(RefusalCode::NameTaken),
    KeepIdempotency::class,
    // A type named by an admin's hand is made once, however often the call is sent (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/affiliationTypes/{affiliationTypeId}', [ReadAffiliationType::class, '__invoke'])->middleware($manage);
Route::patch('/affiliationTypes/{affiliationTypeId}', [ChangeAffiliationType::class, '__invoke'])->middleware([...$manage, DeclareRefusals::using(RefusalCode::NameTaken), RequireIfMatch::of('affiliationTypeId')]);
// Retiring is the type's delete: a retired type is kept for the affiliations and discounts that name it.
Route::delete('/affiliationTypes/{affiliationTypeId}', [RetireAffiliationType::class, '__invoke'])->middleware([...$manage, DeclareRefusals::using(RefusalCode::AlreadyRetired), RequireIfMatch::of('affiliationTypeId')]);

// A person the caller does not reach by the view of people or a relationship is answered not found, as an id that names nobody (R129).
// A person lists their own, without who recorded or ended each, or why.
Route::get('/people/{personId}/affiliations', [ListPersonAffiliations::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Nobody records their own, so nobody gives themselves a lower price. A repeat with the same key answers the first affiliation.
Route::post('/people/{personId}/affiliations', [RecordAffiliation::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::UnknownReference),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/people/{personId}/affiliations/{affiliationId}/end', [EndAffiliation::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AlreadyEnded),
    RequireIfMatch::of('affiliationId'),
]);
