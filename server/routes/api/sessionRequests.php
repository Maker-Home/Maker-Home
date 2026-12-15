<?php

/*
 * The operations of the session requests tag (docs/design.md EVT-17, POR-8): a person asking for a program
 * to be scheduled or suggesting a class, a person's own requests and every one for an admin who runs
 * events, changing a request, withdrawing or closing one, and the thread of messages of a suggestion that
 * names an area. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\SessionRequests\ChangeSessionRequest;
use App\Http\Controllers\Api\SessionRequests\ListPersonSessionRequests;
use App\Http\Controllers\Api\SessionRequests\ListSessionRequestMessages;
use App\Http\Controllers\Api\SessionRequests\ListSessionRequests;
use App\Http\Controllers\Api\SessionRequests\RequestSession;
use App\Http\Controllers\Api\SessionRequests\SendSessionRequestMessage;
use App\Http\Controllers\Api\SessionRequests\WithdrawSessionRequest;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use App\Services\SessionRequests\ProgramAsks;
use Illuminate\Support\Facades\Route;

// A person the caller may not be given is answered not found, as an id that names nobody (R129).
Route::post('/people/{personId}/sessionRequests', [RequestSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    // A program's answer tells a caller these scopes shut out that asking would refuse them.
    CheckScope::using(...ProgramAsks::ASKING_SCOPES),
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::UnknownReference, RefusalCode::SessionScheduled, RefusalCode::AlreadyRequested, RefusalCode::OverLimit),
    // A repeat answers the request the first call made, and makes no second one.
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/people/{personId}/sessionRequests', [ListPersonSessionRequests::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A steward limited to an area is given the suggestions that name an area under it, which the operation's own code asks (PRM-5).
Route::get('/sessionRequests', [ListSessionRequests::class, '__invoke'])->middleware([
    CheckPermission::byPath(eachRecord: true),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A request of a person the caller may not reach is answered not found, as an id that names nothing.
Route::patch('/sessionRequests/{sessionRequestId}', [ChangeSessionRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::SessionScheduled, RefusalCode::AlreadyRequested),
    RequireIfMatch::of('sessionRequestId'),
]);
Route::delete('/sessionRequests/{sessionRequestId}', [WithdrawSessionRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('sessionRequestId'),
]);
// The messages about a suggestion that names an area (EVT-17, EVT-46), one thread between the person who suggested it and
// the stewards of its area: the person reads their own, and a steward of the area, by the permission limited to it, or
// an admin who views every request reads it.
Route::get('/sessionRequests/{sessionRequestId}/messages', [ListSessionRequestMessages::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionRequest', alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The person writes to the stewards, and a steward or an admin to the person, by the permission to change the request.
// A repeat with the same key writes one message.
Route::post('/sessionRequests/{sessionRequestId}/messages', [SendSessionRequestMessage::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionRequest', action: 'edit', alsoFor: [Relationship::Own]),
    // Counted at the door by the messages a person wrote, as in a registration's thread.
    RateLimit::using(RateLimitClass::RegistrationMessage),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::MessagingClosed),
    KeepIdempotency::class,
    // A repeat sent without a key would write the message, and tell its recipients, twice.
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
