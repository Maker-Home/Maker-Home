<?php

/*
 * The operations of the sessions tag (EVT-1, EVT-8, EVT-11, EVT-15, EVT-25, EVT-26, ADM-1): the admins who
 * run sessions make them under their program, change them, give them their times and place and what their
 * registrations open and who teaches them, publish, cancel and repeat them, read every one, drafts and
 * private ones included, list a program's coming sessions and list the areas one can be held in; an
 * instructor of a class schedules a session of it from the member's side; an instructor of a session, an
 * event's host among them, writes its note, sets its links and messages the people registered for it
 * (EVT-11); and the instructor of the practice session starts it over (EVT-48).
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Sessions\CancelSession;
use App\Http\Controllers\Api\Sessions\ChangeSession;
use App\Http\Controllers\Api\Sessions\CreateSession;
use App\Http\Controllers\Api\Sessions\ListPersonSchedulablePrograms;
use App\Http\Controllers\Api\Sessions\ListProgramSessions;
use App\Http\Controllers\Api\Sessions\ListSessionAreas;
use App\Http\Controllers\Api\Sessions\MessageSession;
use App\Http\Controllers\Api\Sessions\MoveSession;
use App\Http\Controllers\Api\Sessions\PublishSession;
use App\Http\Controllers\Api\Sessions\ReadSessionNeighbors;
use App\Http\Controllers\Api\Sessions\RepeatSession;
use App\Http\Controllers\Api\Sessions\ResetPracticeSession;
use App\Http\Controllers\Api\Sessions\SetSessionInstructors;
use App\Http\Controllers\Api\Sessions\SetSessionLinks;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// A session is made under its program (AIP-133). Whoever makes every session makes a draft or a private one;
// an instructor of a class, through the relationship alone, schedules a session of it by its times and its
// areas, published at once, a number a day (EVT-11), which the operation counts as it makes one.
Route::post('/programs/{programId}/sessions', [CreateSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::ProgramInstructor]), AlsoAsks::using('events.session.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::AreaClash, RefusalCode::GuestsNotAllowed, RefusalCode::SessionIncomplete, RefusalCode::NotProgramInstructor),
    KeepIdempotency::class,
    // A session sent twice by a person's hand is made once (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::patch('/sessions/{sessionId}', [ChangeSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]), AlsoAsks::using('events.session.edit'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::SessionCanceled, RefusalCode::PrivateNotPublished, RefusalCode::ProgramFixed, RefusalCode::GuestsNotAllowed, RefusalCode::NotProgramInstructor, RefusalCode::AreaClash, RefusalCode::SessionEnded, RefusalCode::AttendanceTaken),
    // The tag is the named event's alone. The other events of a range are named only through the range, and
    // each is acted on as it stands under its lock, left as it is where it has started, is canceled or holds
    // attendance (EVT-15).
    RequireIfMatch::of('sessionId'),
]);
Route::post('/sessions/{sessionId}/move', [MoveSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::SessionCanceled, RefusalCode::SessionEnded, RefusalCode::AttendanceTaken, RefusalCode::AreaClash),
    KeepIdempotency::class,
    // The tag is the named event's alone. The other events of a range are named only through the range, and
    // each is acted on as it stands under its lock, left as it is where it has started, is canceled or holds
    // attendance (EVT-15).
    RequireIfMatch::of('sessionId'),
]);
Route::put('/sessions/{sessionId}/instructors', [SetSessionInstructors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'session'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::SessionCanceled, RefusalCode::NotProgramInstructor),
    // The tag is the named event's alone. The other events of a range are named only through the range, and
    // each is acted on as it stands under its lock, left as it is where it has started, is canceled or holds
    // attendance (EVT-15).
    RequireIfMatch::of('sessionId'),
]);
// The links an event lists of its own, set whole by whoever manages events and by an instructor of the event
// through the relationship alone while their second factor is live, for each event a range names (EVT-11,
// EVT-15). Nothing is announced.
Route::put('/sessions/{sessionId}/links', [SetSessionLinks::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionLink', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::SessionCanceled),
    // The tag is the named event's alone. The other events of a range are named only through the range, and
    // each is acted on as it stands under its lock, left as it is where it has started, is canceled or holds
    // attendance (EVT-15).
    RequireIfMatch::of('sessionId'),
]);
// Start over on the practice session (EVT-48): its instructor alone, through the relationship, puts the class back
// as it starts, or sets it for the teacher card's guided tour. A press twice is the same as once.
Route::post('/sessions/{sessionId}/reset', [ResetPracticeSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// Message the class: a message to the people registered for an event, each told on the channels they chose and
// written into each open thread, by whoever manages events and by an instructor of the class (EVT-11, EVT-46).
Route::post('/sessions/{sessionId}/message', [MessageSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::SessionCanceled),
    KeepIdempotency::class,
    // A message sent twice by a person's hand is sent once (API-4).
    RequireIdempotencyKey::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/sessions/{sessionId}/publish', [PublishSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::SessionIncomplete, RefusalCode::SessionCanceled, RefusalCode::SessionEnded, RefusalCode::PrivateNotPublished),
    KeepIdempotency::class,
    RequireIfMatch::of('sessionId'),
]);
Route::post('/sessions/{sessionId}/cancel', [CancelSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::SessionEnded),
    KeepIdempotency::class,
    // The tag is the named event's alone. The other events of a range are named only through the range, and
    // each is acted on as it stands under its lock, left as it is where it has started, is canceled or holds
    // attendance (EVT-15).
    RequireIfMatch::of('sessionId'),
]);
Route::post('/sessions/{sessionId}/repeat', [RepeatSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AreaClash, RefusalCode::SessionCanceled, RefusalCode::UnknownReference, RefusalCode::SessionIncomplete, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent twice by a person's hand makes one set (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    // The act makes records, and the event repeated is acted on as it stands under its lock: a repeat of a
    // run's event that is not its last now is refused there.
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A member in good standing reads it too, to name the area of a class they suggest (EVT-17).
Route::get('/sessionAreas', [ListSessionAreas::class, '__invoke'])->middleware([
    CheckPermission::byPath(inGoodStanding: true),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A program's coming classes, from today on, in every state, for a caller who reads every event; the read of the
// program gives the first page as an include (EVT-1, API-25).
Route::get('/programs/{programId}/sessions', [ListProgramSessions::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// An event's place in the list of events, for the admins who step through the list an event's page was
// opened from, with the list's own span and filters (ADM-1).
Route::get('/sessions/{sessionId}/neighbors', [ReadSessionNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'session'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// An instructor of a program schedules a class of it themselves, from the member's side, and it is
// published at once; no role gives it, so an admin makes a class by createSession (EVT-11).
Route::get('/people/{personId}/schedulablePrograms', [ListPersonSchedulablePrograms::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own], addressesPerson: [], resource: 'sessionScheduling'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
