<?php

/*
 * The operations of the identity checks tag (docs/design.md MEM-18): recording that a person's identity
 * document was looked at in person, and listing the checks recorded for a person. Loaded under /api/v1 in
 * the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\IdentityChecks\ListIdentityChecks;
use App\Http\Controllers\Api\IdentityChecks\RecordIdentityCheck;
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
// A person lists their own.
Route::get('/people/{personId}/identityChecks', [ListIdentityChecks::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Given by a role or a certification that carries it by name. Its answer is the person's record, given only to a caller who may see
// their name. Nobody records their own, so nobody accepts their own legal name. A repeat with the same key
// answers the first check.
Route::post('/people/{personId}/identityChecks', [RecordIdentityCheck::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::LegalNameLocked, RefusalCode::Unavailable),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
