<?php

/*
 * The operations of the events tag (docs/design.md EVT-1, EVT-8, EVT-15, EVT-25, EVT-26, ADM-1): the admins
 * who run events make them, change them, give them their meetings and place and what their registrations
 * open and who teaches them, publish, cancel and repeat them, read every one, drafts and private ones included, and list the
 * areas one can be held in; an instructor of a course schedules a class of it from the member's side; and
 * an instructor of a general event changes its text and picture, an instructor of an event sets its links, and an instructor of an event messages the people registered for it (EVT-11). Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Events\CancelEvent;
use App\Http\Controllers\Api\Events\ChangeEvent;
use App\Http\Controllers\Api\Events\ChangeEventText;
use App\Http\Controllers\Api\Events\CreateEvent;
use App\Http\Controllers\Api\Events\ListEventAreas;
use App\Http\Controllers\Api\Events\ListManagedEvents;
use App\Http\Controllers\Api\Events\PublishEvent;
use App\Http\Controllers\Api\Events\ReadClassScheduling;
use App\Http\Controllers\Api\Events\ReadEventNeighbors;
use App\Http\Controllers\Api\Events\ReadManagedEventPicture;
use App\Http\Controllers\Api\Events\RemoveEventPicture;
use App\Http\Controllers\Api\Events\RepeatEvent;
use App\Http\Controllers\Api\Events\ScheduleClass;
use App\Http\Controllers\Api\Events\SendEventMessage;
use App\Http\Controllers\Api\Events\SetEventAccess;
use App\Http\Controllers\Api\Events\SetEventInstructors;
use App\Http\Controllers\Api\Events\SetEventLinks;
use App\Http\Controllers\Api\Events\SetEventMeetings;
use App\Http\Controllers\Api\Events\SetEventPicture;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::post('/events', [CreateEvent::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::AreaClash, RefusalCode::CurrencyRefused, RefusalCode::AgeBandUnknown, RefusalCode::SetOnTheCourse, RefusalCode::GuestsNotAllowed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // An event sent twice by a person's hand is made once (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::patch('/events/{eventId}', [ChangeEvent::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::CurrencyRefused, RefusalCode::AgeBandUnknown, RefusalCode::EventCanceled, RefusalCode::PrivateNotPublished, RefusalCode::SetOnTheCourse, RefusalCode::CourseFixed, RefusalCode::GuestsNotAllowed, RefusalCode::NotCourseInstructor),
    // The tag is the named event's alone. The other events of a range are named only through the range, and
    // each is acted on as it stands under its lock, left as it is where it has started, is canceled or holds
    // attendance (EVT-15).
    RequireIfMatch::of('eventId'),
]);
Route::put('/events/{eventId}/meetings', [SetEventMeetings::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::AreaClash, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::MeetingHasAttendance),
    // The tag is the named event's alone. The other events of a range are named only through the range, and
    // each is acted on as it stands under its lock, left as it is where it has started, is canceled or holds
    // attendance (EVT-15).
    RequireIfMatch::of('eventId'),
]);
Route::put('/events/{eventId}/access', [SetEventAccess::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::EventCanceled),
    RequireIfMatch::of('eventId'),
]);
Route::put('/events/{eventId}/instructors', [SetEventInstructors::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::EventCanceled, RefusalCode::NotCourseInstructor),
    // The tag is the named event's alone. The other events of a range are named only through the range, and
    // each is acted on as it stands under its lock, left as it is where it has started, is canceled or holds
    // attendance (EVT-15).
    RequireIfMatch::of('eventId'),
]);
// The text about a general event, and nothing else of it, by whoever manages events and by an instructor of
// the event through the relationship alone while their second factor is live (EVT-11). A class's text is
// its course's, and is refused.
Route::patch('/events/{eventId}/text', [ChangeEventText::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventTextEdit),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::SetOnTheCourse),
    RequireIfMatch::of('eventId'),
]);
// The links an event lists of its own, set whole by whoever manages events and by an instructor of the event
// through the relationship alone while their second factor is live, for each event a range names (EVT-11,
// EVT-15). Nothing is announced.
Route::put('/events/{eventId}/links', [SetEventLinks::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventTextEdit),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled),
    // The tag is the named event's alone. The other events of a range are named only through the range, and
    // each is acted on as it stands under its lock, left as it is where it has started, is canceled or holds
    // attendance (EVT-15).
    RequireIfMatch::of('eventId'),
]);
// A message to the people registered for an event: one blast to the computed list of its registrants, sent
// now, by whoever manages events and by an instructor of the class (EVT-11, MSG-4).
Route::post('/events/{eventId}/messages', [SendEventMessage::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrantMessageSend),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::NoWorkingChannel, RefusalCode::SettingsNeeded, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A message sent twice by a person's hand is sent once (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A general event's one picture (EVT-38, SEC-17): set in place of the one it had, or removed, by whoever
// changes its text, an instructor of the event among them, until it is canceled, and removed even then. A
// class's picture is its course's, and its own is refused. A PUT, so no idempotency key: the same picture
// sent twice leaves one.
Route::put('/events/{eventId}/picture', [SetEventPicture::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventTextEdit),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::EventCanceled, RefusalCode::SetOnTheCourse, RefusalCode::Unavailable),
    RequireIfMatch::of('eventId'),
]);
Route::delete('/events/{eventId}/picture', [RemoveEventPicture::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventTextEdit),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::SetOnTheCourse),
    RequireIfMatch::of('eventId'),
]);
Route::post('/events/{eventId}/publication', [PublishEvent::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventIncomplete, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::PrivateNotPublished),
    KeepIdempotency::class,
    RequireIfMatch::of('eventId'),
]);
Route::post('/events/{eventId}/cancellation', [CancelEvent::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventEnded),
    KeepIdempotency::class,
    // The tag is the named event's alone. The other events of a range are named only through the range, and
    // each is acted on as it stands under its lock, left as it is where it has started, is canceled or holds
    // attendance (EVT-15).
    RequireIfMatch::of('eventId'),
]);
Route::post('/events/{eventId}/repeats', [RepeatEvent::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AreaClash, RefusalCode::EventCanceled, RefusalCode::UnknownReference, RefusalCode::EventIncomplete, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent twice by a person's hand makes one set (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    // The act makes records, and the event repeated is acted on as it stands under its lock: a repeat of a
    // run's event that is no longer its last is refused there.
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/eventAreas', [ListEventAreas::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/managedEvents', [ListManagedEvents::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/managedEvents/{eventId}/pictures/{eventPictureId}', [ReadManagedEventPicture::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
// An event's place in the list of events, for the admins who step through the list an event's page was
// opened from, with the list's own span and filters (ADM-1, R526).
Route::get('/events/{eventId}/neighbors', [ReadEventNeighbors::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsEventViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// An instructor of a course schedules a class of it themselves, from the member's side, and it is
// published at once; no role gives it, so an admin makes a class by createEvent (EVT-11).
Route::get('/people/{personId}/classScheduling', [ReadClassScheduling::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsClassSchedule),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/courses/{courseId}/classes', [ScheduleClass::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsClassSchedule),
    // A number of classes a day for each person, since each is published at once (EVT-11).
    RateLimit::using(RateLimitClass::ClassScheduling),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::AreaClash, RefusalCode::EventIncomplete, RefusalCode::NotCourseInstructor),
    KeepIdempotency::class,
    // A class sent twice by a person's hand is made once, and the events role told once (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
