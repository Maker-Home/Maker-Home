<?php

/*
 * The sign-in part's operations of the signIn tag (docs/design.md API-14, API-15, API-18, SEC-21,
 * SEC-59): the token in use, reauthentications, a person's sign-in sessions and personal tokens, and the
 * registered clients. Loaded under /api/v1 in the api group. Passport's two OAuth addresses are not
 * operations and are registered by the part's service provider.
 */

declare(strict_types=1);

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\SignIn\ChangeClient;
use App\Http\Controllers\Api\SignIn\EndAllSignInSessions;
use App\Http\Controllers\Api\SignIn\EndSignInSession;
use App\Http\Controllers\Api\SignIn\ListAllPersonalTokens;
use App\Http\Controllers\Api\SignIn\ListClients;
use App\Http\Controllers\Api\SignIn\ListPersonalTokens;
use App\Http\Controllers\Api\SignIn\ListPersonalTokenScopes;
use App\Http\Controllers\Api\SignIn\ListSignInSessions;
use App\Http\Controllers\Api\SignIn\MakePersonalToken;
use App\Http\Controllers\Api\SignIn\ReadClient;
use App\Http\Controllers\Api\SignIn\ReadCurrentToken;
use App\Http\Controllers\Api\SignIn\RegisterClient;
use App\Http\Controllers\Api\SignIn\RemoveClient;
use App\Http\Controllers\Api\SignIn\RequestReauthentication;
use App\Http\Controllers\Api\SignIn\RevokeCurrentToken;
use App\Http\Controllers\Api\SignIn\RevokePersonalToken;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// Making a person's own personal token, and listing the choices for one: named in the path and checked
// against it. No role and no key holds the permission, so nobody makes a token for another person.
$own = static fn (Reauthentication $reauthentication = Reauthentication::None): array => [
    CheckPermission::using(Permission::MembersSignInOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];
// A person's sessions and tokens, listed, ended and revoked by the person or by a role that carries the
// permission (API-18, SEC-21). A caller not shown the person's sign-in, as a payer, a guardian or another
// adult of the household is not, is answered not found on all five, as for an id that names nobody (R129).
$revoke = static fn (): array => [
    CheckPermission::namingPerson(Permission::MembersSignInRevoke, VisibilityClass::SignIn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
// The token and the session in use: the caller's own, so the path names no record. Reading and ending the
// token in use are open to every personal token, whatever its person chose for it (API-18).
$current = static fn (?string $scope = null): array => [
    CheckPermission::ownRecords(Permission::MembersSignInOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    $scope ?? CheckScope::using(TokenScope::Everything),
];
$clients = static fn (Permission $permission, Reauthentication $reauthentication): array => [
    CheckPermission::using($permission),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/tokens/current', [ReadCurrentToken::class, '__invoke'])->middleware([
    ...$current(CheckScope::everyPersonalToken()),
    DeclareRefusals::using(RefusalCode::NotFound),
]);
Route::delete('/tokens/current', [RevokeCurrentToken::class, '__invoke'])->middleware([...$current(CheckScope::everyPersonalToken()), RequireIfMatch::none(NoIfMatch::NamesNoRecord)]);
Route::post('/reauthenticationRequests', [RequestReauthentication::class, '__invoke'])->middleware([
    ...$current(),
    DeclareRefusals::using(RefusalCode::NoReauthenticationAsked, RefusalCode::ReturnAddressRefused),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);

Route::get('/people/{personId}/signInSessions', [ListSignInSessions::class, '__invoke'])->middleware($revoke());
Route::delete('/people/{personId}/signInSessions', [EndAllSignInSessions::class, '__invoke'])->middleware([...$revoke(), RequireIfMatch::none(NoIfMatch::SafeToRepeat)]);
Route::delete('/people/{personId}/signInSessions/{signInSessionId}', [EndSignInSession::class, '__invoke'])->middleware([...$revoke(), RequireIfMatch::none(NoIfMatch::SetMember)]);

Route::get('/people/{personId}/personalTokens', [ListPersonalTokens::class, '__invoke'])->middleware($revoke());
// Every person's live tokens, for a caller who holds the permission apart from any one person: each row only
// where the caller is shown that person's sign-in, by the same rule the path's person is asked (API-18).
Route::get('/personalTokens', [ListAllPersonalTokens::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersSignInRevoke),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/personalTokenScopes', [ListPersonalTokenScopes::class, '__invoke'])->middleware($own());
// Making a personal token asks a reauthentication each time (R63), and no personal token or key makes one (PRM-14).
Route::post('/people/{personId}/personalTokens', [MakePersonalToken::class, '__invoke'])->middleware([
    ...$own(Reauthentication::Recent),
    ChangesCredentials::using(CredentialChange::TokenOrKey),
    DeclareRefusals::using(RefusalCode::PermissionNotHeld),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/people/{personId}/personalTokens/{personalTokenId}', [RevokePersonalToken::class, '__invoke'])->middleware([...$revoke(), RequireIfMatch::none(NoIfMatch::SetMember)]);

Route::get('/clients', [ListClients::class, '__invoke'])->middleware($clients(Permission::SystemClientView, Reauthentication::None));
Route::post('/clients', [RegisterClient::class, '__invoke'])->middleware([
    ...$clients(Permission::SystemClientManage, Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/clients/{clientId}', [ReadClient::class, '__invoke'])->middleware($clients(Permission::SystemClientView, Reauthentication::None));
Route::patch('/clients/{clientId}', [ChangeClient::class, '__invoke'])->middleware([
    ...$clients(Permission::SystemClientManage, Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('clientId'),
]);
// Removing a client asks a reauthentication each time (D185): one call could otherwise lock everyone out.
Route::delete('/clients/{clientId}', [RemoveClient::class, '__invoke'])->middleware([...$clients(Permission::SystemClientManage, Reauthentication::Recent), RequireIfMatch::of('clientId')]);
