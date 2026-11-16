<?php

/*
 * The operations of the calendar tag (docs/design.md EVT-2, EVT-16): the published events and one event's
 * page, which anyone may read, and any site may show. A member reads the events for members whole, and anyone
 * else in a short form. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Http\Controllers\Api\Calendar\ListEvents;
use App\Http\Controllers\Api\Calendar\ReadEvent;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/events', [ListEvents::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/events/{eventId}', [ReadEvent::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
