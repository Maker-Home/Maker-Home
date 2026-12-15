<?php

/*
 * The operations of the time entries tag (docs/design.md INS-1, INS-2, POR-12): an instructor's Start session
 * and End session at a timed class they teach, and a class's list of them. Submitting the class's attendance
 * records the stops still empty. An entry has no id of its own: the path names its class and its person. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\TimeEntries\EndTimeEntry;
use App\Http\Controllers\Api\TimeEntries\ListSessionTimeEntries;
use App\Http\Controllers\Api\TimeEntries\StartTimeEntry;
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
    CheckPermission::byPath(onlyForEach: ['sessionId' => Relationship::Instructor, 'personId' => Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
// Start session is warned of, or refused, earlier than the organization's minutes before the class starts (EVT-9).
Route::post('/sessions/{sessionId}/timeEntries/{personId}/start', [StartTimeEntry::class, '__invoke'])->middleware([
    ...$pressing,
    DeclareRefusals::using(RefusalCode::SessionCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::NotTeachingTime, RefusalCode::TooEarly, RefusalCode::NotAClass),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/sessions/{sessionId}/timeEntries/{personId}/end', [EndTimeEntry::class, '__invoke'])->middleware([
    ...$pressing,
    DeclareRefusals::using(RefusalCode::SessionCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::NotTeachingTime, RefusalCode::NotAClass),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// Read by the class's instructors on the teacher card, each their own entries alone, and whole by an admin
// who sees events.
Route::get('/sessions/{sessionId}/timeEntries', [ListSessionTimeEntries::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
