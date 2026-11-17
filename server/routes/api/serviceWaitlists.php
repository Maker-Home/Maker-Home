<?php

/*
 * The operations of the serviceWaitlists tag (docs/design.md SVC-10): waiting for a unit of an extra
 * service, a person's entries and a service's, reading one and leaving it. A unit offered is taken by
 * takeService. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\ServiceWaitlists\JoinServiceWaitlist;
use App\Http\Controllers\Api\ServiceWaitlists\LeaveServiceWaitlist;
use App\Http\Controllers\Api\ServiceWaitlists\ListPersonServiceWaitlistEntries;
use App\Http\Controllers\Api\ServiceWaitlists\ListServiceWaitlistEntries;
use App\Http\Controllers\Api\ServiceWaitlists\ReadServiceWaitlistEntry;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

// The answer is the person's own entry, so one the caller may not see is answered not found (R129).
Route::post('/people/{personId}/serviceWaitlistEntries', [JoinServiceWaitlist::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceWaitlistJoin),
    // Its callers are always signed in, so each is counted as the person, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::ServiceNotNumbered, RefusalCode::NotInGoodStanding, RefusalCode::ServiceNotFull),
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
Route::get('/people/{personId}/serviceWaitlistEntries', [ListPersonServiceWaitlistEntries::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersServiceWaitlistView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
Route::get('/services/{serviceId}/waitlistEntries', [ListServiceWaitlistEntries::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceHoldingList),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/serviceWaitlistEntries/{serviceWaitlistEntryId}', [ReadServiceWaitlistEntry::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceWaitlistView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
Route::delete('/serviceWaitlistEntries/{serviceWaitlistEntryId}', [LeaveServiceWaitlist::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceWaitlistLeave),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
