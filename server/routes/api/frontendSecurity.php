<?php

/*
 * The operations of the frontendSecurity tag (docs/design.md API-13, SEC-20, SEC-59, MEM-21): a person's
 * own password and sign-in address, read and changed on a first-party frontend's security pages. Loaded
 * under /api/v1 in the api group and, by this file's name, behind the first-party step: each takes the
 * frontend's marked key beside the person's token, and the browser the handle names must be signed in to
 * the session the token names. Each change asks a fresh proof each time, which for a person who has a
 * password is given only with the password in use beside it.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\FrontendSecurity\ChangeOwnPassword;
use App\Http\Controllers\Api\FrontendSecurity\ReadSignInSecurity;
use App\Http\Controllers\Api\FrontendSecurity\RequestOwnSignInAddressChange;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

// A person's own sign-in, named in the path and checked against it.
$own = static fn (FreshProof $proof): array => [
    CheckPermission::using(Permission::MembersSignInOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using($proof),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/people/{personId}/signInSecurity', [ReadSignInSecurity::class, '__invoke'])->middleware($own(FreshProof::None));
Route::put('/people/{personId}/password', [ChangeOwnPassword::class, '__invoke'])->middleware([...$own(FreshProof::Each), AnswerStatus::using(204)]);
Route::post('/people/{personId}/ownSignInAddressChanges', [RequestOwnSignInAddressChange::class, '__invoke'])->middleware([
    ...$own(FreshProof::Each),
    DeclareRefusals::using(RefusalCode::UndoPending),
    AnswerStatus::using(202),
]);
