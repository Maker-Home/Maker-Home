<?php

/*
 * The operations of the event listings tag (docs/design.md EVT-13, EVT-38, QUE-3): the places an event can
 * be posted to now, each place's default by type of event, and marking a listing that waits for a person as
 * posted by hand. Open to a person and to
 * an integration key alike. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\EventListings\ListEventPublishers;
use App\Http\Controllers\Api\EventListings\MarkEventListingPosted;
use App\Http\Controllers\Api\EventListings\SetEventPublisherDefaults;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/eventPublishers', [ListEventPublishers::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsRead),
]);
Route::put('/eventPublishers/{publisherId}/defaults', [SetEventPublisherDefaults::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventPublisher'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsChange),
    DeclareRefusals::using(RefusalCode::NotFound),
    // Made from the place's row of the places an event can be posted to (API-26).
    RequireIfMatch::of('publisherId'),
]);
// A draft or private event is refused, before its listing is looked for, to a caller who does not read every event.
Route::post('/events/{eventId}/listings/{publisherId}/markPosted', [MarkEventListingPosted::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'event', action: 'edit'), AlsoAsks::using('events.event.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsChange),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::Unavailable),
    // A listing is a part of its event, as reading the event gives it (API-26).
    RequireIfMatch::of('eventId'),
]);
