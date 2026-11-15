<?php

/*
 * The sign-in part's operations of the signIn tag (docs/design.md API-14, API-15, API-18, SEC-21,
 * SEC-59): the token in use, fresh proofs, a person's sign-in sessions and personal tokens, and the
 * registered clients. Loaded under /api/v1 in the api group. Passport's two OAuth addresses are not
 * operations and are registered by the part's service provider.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\SignIn\ChangeClient;
use App\Http\Controllers\Api\SignIn\EndAllSignInSessions;
use App\Http\Controllers\Api\SignIn\EndSignInSession;
use App\Http\Controllers\Api\SignIn\ListClients;
use App\Http\Controllers\Api\SignIn\ListPersonalTokens;
use App\Http\Controllers\Api\SignIn\ListSignInSessions;
use App\Http\Controllers\Api\SignIn\MakePersonalToken;
use App\Http\Controllers\Api\SignIn\ReadClient;
use App\Http\Controllers\Api\SignIn\ReadCurrentToken;
use App\Http\Controllers\Api\SignIn\RegisterClient;
use App\Http\Controllers\Api\SignIn\RemoveClient;
use App\Http\Controllers\Api\SignIn\RequestFreshProof;
use App\Http\Controllers\Api\SignIn\RevokeCurrentToken;
use App\Http\Controllers\Api\SignIn\RevokePersonalToken;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

// A person's own sessions and tokens, named in the path and checked against it.
$own = static fn (FreshProof $proof = FreshProof::None): array => [
    CheckPermission::using(Permission::MembersSignInOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using($proof),
    CheckScope::using(TokenScope::Everything),
];
// The token and the session in use: the caller's own, so the path names no record.
$current = static fn (TokenScope ...$scopes): array => [
    CheckPermission::ownRecords(Permission::MembersSignInOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(...($scopes === [] ? [TokenScope::Everything] : $scopes)),
];
$clients = static fn (Permission $permission, FreshProof $proof): array => [
    CheckPermission::using($permission),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using($proof),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/tokens/current', [ReadCurrentToken::class, '__invoke'])->middleware([
    ...$current(TokenScope::Everything, TokenScope::PersonalToken),
    DeclareRefusals::using(RefusalCode::NotFound),
]);
Route::delete('/tokens/current', [RevokeCurrentToken::class, '__invoke'])->middleware($current());
Route::post('/freshProofRequests', [RequestFreshProof::class, '__invoke'])->middleware([
    ...$current(),
    DeclareRefusals::using(RefusalCode::NoProofAsked, RefusalCode::ReturnAddressRefused),
    AnswerStatus::using(201),
]);

Route::get('/people/{personId}/signInSessions', [ListSignInSessions::class, '__invoke'])->middleware($own());
Route::delete('/people/{personId}/signInSessions', [EndAllSignInSessions::class, '__invoke'])->middleware($own());
Route::delete('/people/{personId}/signInSessions/{signInSessionId}', [EndSignInSession::class, '__invoke'])->middleware($own());

Route::get('/people/{personId}/personalTokens', [ListPersonalTokens::class, '__invoke'])->middleware($own());
// Making a personal token asks a fresh proof each time (R63), so a token cannot make one that outlasts it.
Route::post('/people/{personId}/personalTokens', [MakePersonalToken::class, '__invoke'])->middleware([...$own(FreshProof::Recent), AnswerStatus::using(201)]);
Route::delete('/people/{personId}/personalTokens/{personalTokenId}', [RevokePersonalToken::class, '__invoke'])->middleware($own());

Route::get('/clients', [ListClients::class, '__invoke'])->middleware($clients(Permission::SystemClientView, FreshProof::None));
Route::post('/clients', [RegisterClient::class, '__invoke'])->middleware([
    ...$clients(Permission::SystemClientManage, FreshProof::Recent),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    AnswerStatus::using(201),
]);
Route::get('/clients/{clientId}', [ReadClient::class, '__invoke'])->middleware($clients(Permission::SystemClientView, FreshProof::None));
Route::patch('/clients/{clientId}', [ChangeClient::class, '__invoke'])->middleware([
    ...$clients(Permission::SystemClientManage, FreshProof::Recent),
    DeclareRefusals::using(RefusalCode::UnknownReference),
]);
// Removing a client asks a fresh proof each time (D185): one call could otherwise lock everyone out.
Route::delete('/clients/{clientId}', [RemoveClient::class, '__invoke'])->middleware($clients(Permission::SystemClientManage, FreshProof::Recent));
