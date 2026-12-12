<?php

/*
 * The incoming-webhook operations of the hooks tag (docs/design.md INT-9, OPS-13, D164): the one address a
 * plugin's outside system calls, and the log of what it called with, with replay and giving up a
 * failed call. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Hooks\ListIncomingWebhooks;
use App\Http\Controllers\Api\Hooks\ReadIncomingWebhook;
use App\Http\Controllers\Api\Hooks\ReadIncomingWebhookNeighbors;
use App\Http\Controllers\Api\Hooks\ReceiveIncomingWebhook;
use App\Http\Controllers\Api\Hooks\RefuseIncomingWebhook;
use App\Http\Controllers\Api\Hooks\ReplayIncomingWebhook;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::post('/plugins/{pluginId}/incomingWebhooks', [ReceiveIncomingWebhook::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::IncomingNotification),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NoCredential),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::get('/incomingWebhooks', [ListIncomingWebhooks::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/incomingWebhooks/{incomingWebhookId}', [ReadIncomingWebhook::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/incomingWebhooks/{incomingWebhookId}/neighbors', [ReadIncomingWebhookNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'incomingWebhook'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/incomingWebhooks/{incomingWebhookId}/replay', [ReplayIncomingWebhook::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CallNotKept, RefusalCode::PluginSwitchedOff, RefusalCode::Unavailable),
    KeepIdempotency::class,
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/incomingWebhooks/{incomingWebhookId}/refuse', [RefuseIncomingWebhook::class, '__invoke'])->middleware([
    // Whoever may replay a failed incoming webhook may dismiss it.
    CheckPermission::byPath(action: 'replay'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotFailed),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
