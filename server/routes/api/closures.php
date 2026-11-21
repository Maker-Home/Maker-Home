<?php

/*
 * The operations of the closures tag (docs/design.md EVT-27): the board declaring the organization closed
 * for a period, with the events of it canceled or their instructors asked, lifting a closure, and reading
 * them. Declaring and lifting are for a caller at the highest level of events, a person or a key, with a fresh
 * reauthentication. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Closures\DeclareClosure;
use App\Http\Controllers\Api\Closures\LiftClosure;
use App\Http\Controllers\Api\Closures\ListClosures;
use App\Http\Controllers\Api\Closures\ReadClosure;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

$view = [
    CheckPermission::using(Permission::EventsClosureView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$declare = [
    CheckPermission::using(Permission::EventsClosureDeclare),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/closures', [ListClosures::class, '__invoke'])->middleware($view);
Route::post('/closures', [DeclareClosure::class, '__invoke'])->middleware([
    ...$declare,
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::EventEnded, RefusalCode::NotFound, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A closure sent twice declares once and cancels each class once.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/closures/{closureId}', [ReadClosure::class, '__invoke'])->middleware($view);
Route::post('/closures/{closureId}/reopening', [LiftClosure::class, '__invoke'])->middleware([
    ...$declare,
    DeclareRefusals::using(RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A lifting sent twice tells nobody twice.
    RequireIdempotencyKey::class,
    RequireIfMatch::of('closureId'),
]);
