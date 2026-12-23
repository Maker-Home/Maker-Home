<?php

/*
 * The operations of the clients tag (API-14, `docs/reference/identityAndSignIn.md`): the registered clients
 * that ask people to sign in to them, each with its return addresses and its secret. They are the
 * system's, not a member's sign-in. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Clients\ChangeClient;
use App\Http\Controllers\Api\Clients\ListClients;
use App\Http\Controllers\Api\Clients\ReadClient;
use App\Http\Controllers\Api\Clients\ReadClientNeighbors;
use App\Http\Controllers\Api\Clients\RegisterClient;
use App\Http\Controllers\Api\Clients\RemoveClient;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

$clients = static fn (string $permission, Reauthentication $reauthentication): array => [
    $permission,
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/clients', [ListClients::class, '__invoke'])->middleware($clients(CheckPermission::byPath(), Reauthentication::None));
Route::post('/clients', [RegisterClient::class, '__invoke'])->middleware([
    ...$clients(CheckPermission::byPath(), Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/clients/{clientId}', [ReadClient::class, '__invoke'])->middleware($clients(CheckPermission::byPath(), Reauthentication::None));
Route::get('/clients/{clientId}/neighbors', [ReadClientNeighbors::class, '__invoke'])->middleware($clients(CheckPermission::byPath(resource: 'client'), Reauthentication::None));
Route::patch('/clients/{clientId}', [ChangeClient::class, '__invoke'])->middleware([
    ...$clients(CheckPermission::byPath(), Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('clientId'),
]);
// Removing a client asks a reauthentication each time (D185): one call could otherwise lock everyone out.
Route::delete('/clients/{clientId}', [RemoveClient::class, '__invoke'])->middleware([...$clients(CheckPermission::byPath(), Reauthentication::Recent), RequireIfMatch::of('clientId')]);
