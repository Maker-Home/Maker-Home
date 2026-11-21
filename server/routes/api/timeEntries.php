<?php

/*
 * The operations of the time entries tag (docs/design.md INS-1, INS-2, POR-12): an instructor's Start class
 * and End class at a meeting of a timed class they teach, an admin's correction of the times, and a class's
 * list of them. Submitting the class's attendance records the stops still empty. An entry has no id of its
 * own: the path names its meeting and its person. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\TimeEntries\CorrectTimeEntry;
use App\Http\Controllers\Api\TimeEntries\EndClass;
use App\Http\Controllers\Api\TimeEntries\ListEventTimeEntries;
use App\Http\Controllers\Api\TimeEntries\StartClass;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// An instructor presses for themselves alone, through the relationship over the class, while their second
// factor is live; no role gives it, and the moment is the server's own. The path's person is the caller.
$pressing = [
    CheckPermission::namingPerson(Permission::EventsTimeEntryRecord),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
// Start class is warned of, or refused, earlier than the organization's minutes before the meeting (EVT-9).
Route::put('/eventMeetings/{meetingId}/timeEntries/{personId}/start', [StartClass::class, '__invoke'])->middleware([
    ...$pressing,
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::NotTeachingTime, RefusalCode::TooEarly),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::put('/eventMeetings/{meetingId}/timeEntries/{personId}/end', [EndClass::class, '__invoke'])->middleware([
    ...$pressing,
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::NotTeachingTime),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// Taken at any time, attendance submitted or not, by a person who has just proven who they are.
Route::put('/eventMeetings/{meetingId}/timeEntries/{personId}/correction', [CorrectTimeEntry::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyTimeEntryCorrect),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::Unavailable),
    RequireIfMatch::of('timeEntry'),
]);
// Read by the class's instructors on the teacher card, each their own entries alone, and whole by an admin
// who sees events.
Route::get('/events/{eventId}/timeEntries', [ListEventTimeEntries::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsTimeEntryView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
