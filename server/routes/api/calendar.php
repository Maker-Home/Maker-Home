<?php

/*
 * The operations of the calendar tag (docs/design.md EVT-2, EVT-16, EVT-11, EVT-26): the published events, one
 * event's page, its picture and the photo each of its instructors gave, and the times areas are taken by
 * private uses, which anyone may read, and any site may show. A member reads the events for members whole, and anyone
 * else in a short form. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Http\Controllers\Api\Calendar\ListAreaBusyTimes;
use App\Http\Controllers\Api\Calendar\ListEvents;
use App\Http\Controllers\Api\Calendar\ReadEvent;
use App\Http\Controllers\Api\Calendar\ReadEventInstructorPhoto;
use App\Http\Controllers\Api\Calendar\ReadEventPicture;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/events', [ListEvents::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.event.view', AlsoAsks::builtIn('events.event.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // The filter by run alone is taken only from a caller who reads every event.
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
// A private use of an area, with nothing of it but the area and its times (EVT-26).
Route::get('/areaBusyTimes', [ListAreaBusyTimes::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/events/{eventId}', [ReadEvent::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.event.view', AlsoAsks::builtIn('events.event.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
// Counted against the address as every public read of a file is.
Route::get('/events/{eventId}/instructors/{personId}/photo', [ReadEventInstructorPhoto::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using(AlsoAsks::builtIn('events.event.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
// An event's picture, given to every caller who may read the event whole (EVT-38), counted against the
// address as every public read of a file is.
Route::get('/events/{eventId}/pictures/{eventPictureId}', [ReadEventPicture::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using(AlsoAsks::builtIn('events.event.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
