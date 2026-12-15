<?php

/*
 * The operations of the class change requests tag (docs/design.md EVT-11, QUE-3): an instructor asking for
 * a class they teach to be moved or canceled, made at once while nobody is signed up for it, the requests of one class and every one for an admin who runs
 * events, one request by itself and its place in its class's list, withdrawing one's own, and an admin's approval or decline. Loaded under
 * /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\SessionChangeRequests\ApproveSessionChangeRequest;
use App\Http\Controllers\Api\SessionChangeRequests\DeclineSessionChangeRequest;
use App\Http\Controllers\Api\SessionChangeRequests\ListChangeRequests;
use App\Http\Controllers\Api\SessionChangeRequests\ListSessionChangeRequests;
use App\Http\Controllers\Api\SessionChangeRequests\ReadSessionChangeRequest;
use App\Http\Controllers\Api\SessionChangeRequests\ReadSessionChangeRequestNeighbors;
use App\Http\Controllers\Api\SessionChangeRequests\RequestSessionChange;
use App\Http\Controllers\Api\SessionChangeRequests\WithdrawSessionChangeRequest;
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

// Only an instructor of the class asks, through the relationship, while their second factor is live. While
// nobody is signed up for the class, the move or the cancel is made at once, so a double booking is refused,
// and each made at once is asked and counted, in the operation, against the classes the person schedules in a
// day (EVT-11); a request that waits for an admin is never refused for that number.
Route::post('/sessions/{sessionId}/changeRequests', [RequestSessionChange::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionChangeRequest', onlyFor: [Relationship::Instructor]), AlsoAsks::using('events.session.view'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChangeRequestPending, RefusalCode::SessionCanceled, RefusalCode::SessionEnded, RefusalCode::UnknownReference, RefusalCode::AttendanceTaken, RefusalCode::AreaClash),
    // A repeat answers the request the first call made, and makes no second one.
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// An admin who runs events reads every request of the class; an instructor of it, their own.
Route::get('/sessions/{sessionId}/changeRequests', [ListSessionChangeRequests::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionChangeRequest', alsoFor: [Relationship::Instructor]), AlsoAsks::using('events.sessionChangeRequest.mine.view'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A request's place in the list of its class's requests, read as the list is, under its permission: an admin who
// runs events steps through every one, an instructor of the class through their own alone, and the request the
// path names is answered or missing as reading it is. The list takes no filter (ADM-1).
Route::get('/sessions/{sessionId}/changeRequests/{sessionChangeRequestId}/neighbors', [ReadSessionChangeRequestNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionChangeRequest', alsoFor: [Relationship::Instructor]), AlsoAsks::using('events.sessionChangeRequest.mine.view'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/sessionChangeRequests', [ListChangeRequests::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionChangeRequestList'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A request another instructor of the class asked is answered as one that is not there.
Route::delete('/sessionChangeRequests/{sessionChangeRequestId}', [WithdrawSessionChangeRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChangeRequestDecided),
    RequireIfMatch::of('sessionChangeRequestId'),
]);
// The request by itself: to an admin who reads every request, and to the instructor who asked it.
Route::get('/sessionChangeRequests/{sessionChangeRequestId}', [ReadSessionChangeRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Decided by a caller who also holds what the move or the cancel itself asks; the change is made as an
// admin's own is.
Route::post('/sessionChangeRequests/{sessionChangeRequestId}/approve', [ApproveSessionChangeRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('events.session.edit'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChangeRequestDecided, RefusalCode::AreaClash, RefusalCode::SessionCanceled, RefusalCode::SessionEnded, RefusalCode::UnknownReference, RefusalCode::AttendanceTaken, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::of('sessionChangeRequestId'),
]);
Route::post('/sessionChangeRequests/{sessionChangeRequestId}/decline', [DeclineSessionChangeRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('events.session.edit'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChangeRequestDecided, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::of('sessionChangeRequestId'),
]);
