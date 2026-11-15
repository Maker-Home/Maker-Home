<?php

/*
 * The operations of the calendar tag (docs/design.md EVT-2, EVT-16): the published events and one event's
 * page, which anyone may read, and any site may show. A member also reads the events for members. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Controllers\Api\Calendar\ListEvents;
use App\Http\Controllers\Api\Calendar\ReadEvent;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/events', [ListEvents::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::none(),
]);
Route::get('/events/{eventId}', [ReadEvent::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::AudienceExcludes),
]);
