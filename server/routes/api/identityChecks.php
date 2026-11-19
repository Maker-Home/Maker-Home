<?php

/*
 * The operations of the identity checks tag (docs/design.md MEM-18): recording that a person's identity
 * document was looked at in person, and listing the checks recorded for a person. Loaded under /api/v1 in
 * the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\IdentityChecks\ListIdentityChecks;
use App\Http\Controllers\Api\IdentityChecks\RecordIdentityCheck;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\NoKeyYet;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
// A person lists their own.
Route::get('/people/{personId}/identityChecks', [ListIdentityChecks::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersIdentityCheckView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// For a person only, given by a role alone. Its answer is the person's record, given only to a caller who may see
// their name. Nobody records their own, so nobody accepts their own legal name. A repeat with the same key
// answers the first check.
Route::post('/people/{personId}/identityChecks', [RecordIdentityCheck::class, '__invoke'])->middleware([
    NoKeyYet::class,
    CheckPermission::using(Permission::MembersIdentityCheckRecord),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::LegalNameLocked),
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
