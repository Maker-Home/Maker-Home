<?php

/*
 * The operations of the itemWaitlists tag (docs/design.md SVC-10): waiting for a unit of an extra
 * item, a person's entries and an item's, reading one and leaving it. A unit offered is taken by
 * takeItem. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\ItemWaitlists\JoinItemWaitlist;
use App\Http\Controllers\Api\ItemWaitlists\LeaveItemWaitlist;
use App\Http\Controllers\Api\ItemWaitlists\ListItemWaitlistEntries;
use App\Http\Controllers\Api\ItemWaitlists\ListPersonItemWaitlistEntries;
use App\Http\Controllers\Api\ItemWaitlists\ReadItemWaitlistEntry;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// The answer is the person's own entry, so one the caller may not see is refused (R129).
Route::post('/people/{personId}/itemWaitlistEntries', [JoinItemWaitlist::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::Payer]),
    // Its callers are always signed in, so each is counted as the person, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::ItemNotNumbered, RefusalCode::NotInGoodStanding, RefusalCode::ItemNotFull),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/people/{personId}/itemWaitlistEntries', [ListPersonItemWaitlistEntries::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/items/{itemId}/waitlistEntries', [ListItemWaitlistEntries::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'itemWaitlistEntry'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/itemWaitlistEntries/{itemWaitlistEntryId}', [ReadItemWaitlistEntry::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::delete('/itemWaitlistEntries/{itemWaitlistEntryId}', [LeaveItemWaitlist::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('itemWaitlistEntryId'),
]);
