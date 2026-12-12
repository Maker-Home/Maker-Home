<?php

/*
 * The operations of the calendar feeds tag (docs/design.md EVT-14, API-23): the public feed of the events,
 * a person's private feed of what they are registered for, and the secret address of that feed, made by the
 * person alone. Loaded under /api/v1 in the api group.
 *
 * Both feeds are public: a calendar program cannot sign in. The private feed's credential is the secret in
 * its address, and the person's id alone is none.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\CalendarFeeds\MakeCalendarFeedAddress;
use App\Http\Controllers\Api\CalendarFeeds\ReadCalendarFeed;
use App\Http\Controllers\Api\CalendarFeeds\ReadPersonCalendarFeed;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/calendarFeed', [ReadCalendarFeed::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
// The secret in the query is the credential; a wrong one is counted against the caller's address.
Route::get('/people/{personId}/calendarFeed', [ReadPersonCalendarFeed::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
// The person's own alone. No idempotency key: a kept answer would hold the address.
Route::post('/people/{personId}/calendarFeed/resetAddress', [MakeCalendarFeedAddress::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
