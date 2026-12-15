<?php

/*
 * The operations of the closures tag (docs/design.md EVT-27): the board declaring the organization closed
 * for a period, with the events of it canceled or their instructors asked and its announcement posted,
 * lifting a closure, with its announcement ended and a reopening one posted, and reading them. No member is
 * told by a closure itself: its announcements tell them. Declaring and lifting are for a caller who
 * holds the closure's permission and may also post an announcement, which the operation asks, a person or a key,
 * with a fresh reauthentication, as posting asks. A closure's place in the list is read as the list is. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Closures\DeclareClosure;
use App\Http\Controllers\Api\Closures\LiftClosure;
use App\Http\Controllers\Api\Closures\ListClosures;
use App\Http\Controllers\Api\Closures\ReadClosure;
use App\Http\Controllers\Api\Closures\ReadClosureNeighbors;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

$view = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$declare = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/closures', [ListClosures::class, '__invoke'])->middleware($view);
Route::post('/closures', [DeclareClosure::class, '__invoke'])->middleware([
    ...$declare, AlsoAsks::using('messages.broadcast.send'),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::SessionEnded, RefusalCode::NotFound, RefusalCode::Unavailable, RefusalCode::PermissionMissing, RefusalCode::ChannelUnsupported, RefusalCode::SettingsNeeded),
    KeepIdempotency::class,
    // A closure sent twice declares once, cancels each class once and posts one announcement.
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/closures/{closureId}', [ReadClosure::class, '__invoke'])->middleware($view);
// A closure's place in the list of closures, read as the list is, under its permission: the list takes no filter (ADM-1).
Route::get('/closures/{closureId}/neighbors', [ReadClosureNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'closure'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/closures/{closureId}/lift', [LiftClosure::class, '__invoke'])->middleware([
    ...$declare, AlsoAsks::using('messages.broadcast.send'),
    DeclareRefusals::using(RefusalCode::Unavailable, RefusalCode::PermissionMissing, RefusalCode::ChannelUnsupported, RefusalCode::SettingsNeeded, RefusalCode::UnknownReference),
    KeepIdempotency::class,
    // A lifting sent twice posts one reopening announcement.
    RequireIdempotencyKey::class,
    RequireIfMatch::of('closureId'),
]);
