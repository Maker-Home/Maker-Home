<?php

/*
 * The operations of the identity checks tag (docs/design.md MEM-18, SEC-35): recording that a person's
 * identity document was looked at in person, listing the checks recorded for a person, and keeping and
 * opening the image of a check's document where images are kept. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\IdentityChecks\ListIdentityChecks;
use App\Http\Controllers\Api\IdentityChecks\ReadIdentityCheckImage;
use App\Http\Controllers\Api\IdentityChecks\RecordIdentityCheck;
use App\Http\Controllers\Api\IdentityChecks\SetIdentityCheckImage;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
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
// For a person only, by a role. Its answer is the person's record, given only to a caller who may see
// their name. A repeat with the same key answers the first check.
Route::post('/people/{personId}/identityChecks', [RecordIdentityCheck::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersIdentityCheckRecord),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
// Whoever sees the check reaches the operation; its own code then lets the person add their own, and a
// caller who may record a check of the person add one (SEC-35). A check whose person's name the caller
// may not see is answered not found, as an id that names nothing.
Route::put('/identityChecks/{identityCheckId}/image', [SetIdentityCheckImage::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersIdentityCheckView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::ImageNotKept, RefusalCode::Unavailable),
]);
// For a person only, the person their own, behind a reauthentication, whoever opens it (SEC-35, SEC-59).
// A caller who may not open the check's image is answered not found, as a check with none.
Route::get('/identityChecks/{identityCheckId}/image', [ReadIdentityCheckImage::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersIdentityDocumentOpen),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
