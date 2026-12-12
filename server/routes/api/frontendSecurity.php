<?php

/*
 * The operations of the frontendSecurity tag (docs/design.md API-13, SEC-20, SEC-59, MEM-21): a person's
 * own password and sign-in address, read and changed on a first-party frontend's security pages. Loaded
 * under /api/v1 in the api group and, by this file's name, behind the first-party step: each takes the
 * frontend's marked key beside the person's token, and the browser the handle names must be signed in to
 * the session the token names. Each change asks a reauthentication each time, which for a person who has a
 * password is given only with the password in use beside it.
 */

declare(strict_types=1);

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\FrontendSecurity\ChangeOwnPassword;
use App\Http\Controllers\Api\FrontendSecurity\ReadSignInSecurity;
use App\Http\Controllers\Api\FrontendSecurity\RequestOwnSignInAddressChange;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// A person's own sign-in, named in the path and checked against it.
$own = static fn (Reauthentication $reauthentication): array => [
    CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/people/{personId}/signInSecurity', [ReadSignInSecurity::class, '__invoke'])->middleware([...$own(Reauthentication::None), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state')]);
Route::put('/people/{personId}/password', [ChangeOwnPassword::class, '__invoke'])->middleware([
    ...$own(Reauthentication::Each), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    ChangesCredentials::using(CredentialChange::Password),
    SetResponseStatus::using(204),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/people/{personId}/ownSignInAddressChanges', [RequestOwnSignInAddressChange::class, '__invoke'])->middleware([
    ...$own(Reauthentication::Each), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    ChangesCredentials::using(CredentialChange::SignInAddress),
    DeclareRefusals::using(RefusalCode::UndoPending),
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
