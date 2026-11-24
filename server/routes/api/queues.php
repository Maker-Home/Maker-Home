<?php

/*
 * The operations of the queues tag (docs/design.md QUE-1 to QUE-4, D155): the caller's queues, a queue's
 * settings, its items, and taking, giving back and noting an item. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Controllers\Api\Queues\AddQueueItemNote;
use App\Http\Controllers\Api\Queues\ChangeQueue;
use App\Http\Controllers\Api\Queues\ListQueueItems;
use App\Http\Controllers\Api\Queues\ListQueues;
use App\Http\Controllers\Api\Queues\ReadQueue;
use App\Http\Controllers\Api\Queues\ReleaseQueueItem;
use App\Http\Controllers\Api\Queues\TakeQueueItem;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/queues', [ListQueues::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'queueItem', onlyFor: [BuiltInHolder::SignedIn], ownRecords: true),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/queues/{queueKey}', [ReadQueue::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/queues/{queueKey}', [ChangeQueue::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('queueKey'),
]);
Route::get('/queues/{queueKey}/items', [ListQueueItems::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'queueItem', onlyFor: [Relationship::QueueRole]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/queues/{queueKey}/items/{queueItemId}/take', [TakeQueueItem::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'queueItem', onlyFor: [Relationship::QueueRole]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::TakenByAnother),
    RequireIfMatch::of('queueItemId'),
]);
Route::post('/queues/{queueKey}/items/{queueItemId}/release', [ReleaseQueueItem::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'queueItem', onlyFor: [Relationship::QueueRole]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::TakenByAnother),
    RequireIfMatch::of('queueItemId'),
]);
Route::post('/queues/{queueKey}/items/{queueItemId}/notes', [AddQueueItemNote::class, '__invoke'])->middleware([
    CheckPermission::partOf('queueItem', onlyFor: [Relationship::QueueRole]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
