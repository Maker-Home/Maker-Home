<?php

/*
 * The operations of the frontendAuthenticators tag (docs/design.md API-13, SEC-2, SEC-59): a person's own
 * authenticator apps and recovery codes, read and changed on a first-party frontend's security page.
 * Loaded under /api/v1 in the api group and, by this file's name, behind the first-party step: each takes
 * the frontend's marked key beside the person's token, for a browser signed in to the token's sign-in
 * session. None takes an idempotency key: each answer that carries a secret is answered once and kept
 * nowhere. Confirming a set-up checks a code, and keeps its own transactions so that the count of a wrong
 * one stands when the call is refused.
 */

declare(strict_types=1);

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\FrontendAuthenticators\BeginAuthenticatorSetUp;
use App\Http\Controllers\Api\FrontendAuthenticators\ConfirmAuthenticatorSetUp;
use App\Http\Controllers\Api\FrontendAuthenticators\MakeRecoveryCodes;
use App\Http\Controllers\Api\FrontendAuthenticators\ReadSecondFactors;
use App\Http\Controllers\Api\FrontendAuthenticators\RemoveAuthenticator;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// A person's own second factors, named in the path and checked against it.
$own = static fn (RateLimitClass $class, Reauthentication $reauthentication): array => [
    CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own]),
    RateLimit::using($class),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/people/{personId}/secondFactors', [ReadSecondFactors::class, '__invoke'])->middleware([...$own(RateLimitClass::SignedInMember, Reauthentication::None), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state')]);
Route::post('/people/{personId}/authenticatorSetUps', [BeginAuthenticatorSetUp::class, '__invoke'])->middleware([
    ...$own(RateLimitClass::SignedInMember, Reauthentication::Each), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    ChangesCredentials::using(CredentialChange::SecondFactor),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// The set-up that waits in this browser is the gate, so no reauthentication is asked again; the code is a guess.
Route::post('/people/{personId}/authenticators', [ConfirmAuthenticatorSetUp::class, '__invoke'])->middleware([
    ...$own(RateLimitClass::SignIn, Reauthentication::None), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    ChangesCredentials::using(CredentialChange::SecondFactor),
    KeepsOwnTransactions::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/people/{personId}/authenticators/{authenticatorId}', [RemoveAuthenticator::class, '__invoke'])->middleware([
    ...$own(RateLimitClass::SignedInMember, Reauthentication::Each), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    ChangesCredentials::using(CredentialChange::SecondFactor),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::post('/people/{personId}/recoveryCodeSets', [MakeRecoveryCodes::class, '__invoke'])->middleware([
    ...$own(RateLimitClass::SignedInMember, Reauthentication::Each), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    ChangesCredentials::using(CredentialChange::SecondFactor),
    DeclareRefusals::using(RefusalCode::NoSecondFactor),
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
