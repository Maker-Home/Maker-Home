<?php

/*
 * The operations of the event waitlist entries tag (docs/design.md EVT-6, EVT-31): joining the waitlist of an
 * event and leaving it, the waitlist of an event and a person's own entries listed, and an entry read. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\SessionWaitlistEntries\JoinSessionWaitlist;
use App\Http\Controllers\Api\SessionWaitlistEntries\LeaveSessionWaitlist;
use App\Http\Controllers\Api\SessionWaitlistEntries\ListPersonSessionWaitlistEntries;
use App\Http\Controllers\Api\SessionWaitlistEntries\ListSessionWaitlistEntries;
use App\Http\Controllers\Api\SessionWaitlistEntries\ReadSessionWaitlistEntry;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/sessions/{sessionId}/waitlistEntries', [ListSessionWaitlistEntries::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionWaitlistEntry'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A place's link reaches that one place: read, left, and its offered seat taken (SEC-32).
Route::get('/sessionWaitlistEntries/{sessionWaitlistEntryId}', [ReadSessionWaitlistEntry::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::WaitlistEntryLink),
]);
Route::get('/people/{personId}/sessionWaitlistEntries', [ListPersonSessionWaitlistEntries::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::delete('/sessionWaitlistEntries/{sessionWaitlistEntryId}', [LeaveSessionWaitlist::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::WaitlistEntryLink),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('sessionWaitlistEntryId'),
]);
// Public: a person signed in, or a caller nobody signed in who sends an address, joins a full event's
// waitlist. The email typed is counted by the operation, as for buying seats (SEC-14).
Route::post('/sessions/{sessionId}/waitlistEntries', [JoinSessionWaitlist::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.session.view'),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::PermissionMissing, RefusalCode::UnknownReference, RefusalCode::OverLimit, RefusalCode::RegistrationNotHere, RefusalCode::SessionCanceled, RefusalCode::SessionEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::EmailRefused, RefusalCode::AudienceExcludes, RefusalCode::CertificationRequired, RefusalCode::AlreadyRegistered, RefusalCode::SessionNotFull),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
