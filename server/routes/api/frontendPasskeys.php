<?php

/*
 * The operations of the frontendPasskeys tag (docs/design.md SEC-2, SEC-59, API-13, R274): a person's own
 * passkeys and security keys, begun, registered and removed through a first-party frontend, each of the
 * address it was made at. Loaded under /api/v1 behind the first-party step, as every route file named
 * frontend… is: each takes the person's token beside the frontend's marked key and the browser's handle.
 */

declare(strict_types=1);

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\FrontendPasskeys\BeginPasskeySetUp;
use App\Http\Controllers\Api\FrontendPasskeys\RegisterPasskey;
use App\Http\Controllers\Api\FrontendPasskeys\RemovePasskey;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::post('/people/{personId}/passkeySetUps', [BeginPasskeySetUp::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own]), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::Each),
    CheckScope::using(TokenScope::Everything),
    ChangesCredentials::using(CredentialChange::SecondFactor),
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The set-up waiting in the browser, begun with a reauthentication, is the gate; the options' one use is
// claimed before the passkey is stored, so the operation keeps its own transactions.
Route::post('/people/{personId}/passkeys', [RegisterPasskey::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own]), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    ChangesCredentials::using(CredentialChange::SecondFactor),
    KeepsOwnTransactions::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/people/{personId}/passkeys/{passkeyId}', [RemovePasskey::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own]), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::Each),
    CheckScope::using(TokenScope::Everything),
    ChangesCredentials::using(CredentialChange::SecondFactor),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
