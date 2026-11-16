<?php

/*
 * The operations of the rooms tag (docs/design.md EVT-25): the rooms events are held in, each a name an
 * admin enters, which the admins who schedule events list, make, rename and retire. Loaded under /api/v1
 * in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Rooms\ChangeRoom;
use App\Http\Controllers\Api\Rooms\CreateRoom;
use App\Http\Controllers\Api\Rooms\ListRooms;
use App\Http\Controllers\Api\Rooms\RetireRoom;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

$manage = [
    CheckPermission::using(Permission::EventsRoomManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/rooms', [ListRooms::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRoomView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/rooms', [CreateRoom::class, '__invoke'])->middleware([
    ...$manage,
    KeepIdempotency::class,
    // A room made by an admin's hand is made once, however often the call is sent (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
Route::patch('/rooms/{roomId}', [ChangeRoom::class, '__invoke'])->middleware($manage);
Route::delete('/rooms/{roomId}', [RetireRoom::class, '__invoke'])->middleware($manage);
