<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Events\ScheduleClassRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Courses\Course;
use App\Services\Events\ClassScheduling;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Support\Api\Caller;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * Schedule a class of a course one is an instructor of, from the member's side (docs/design.md EVT-11,
 * POR-12, EVT-1, EVT-25): made as an admin's making of a class of that course makes it, in the area named,
 * with the caller as its one instructor, and published at once, with no admin's step between. The events
 * role is told. A double booking of the area is answered `areaClash` until the caller says to save it
 * anyway. The idempotency key is required, so a class sent twice is made once. Answered as the calendar
 * answers the event.
 */
final readonly class ScheduleClass
{
    /**
     * @param  ClassScheduling  $scheduling  Schedules it.
     * @param  PersonRecords  $people  The caller's person.
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     * @param  PermissionAnswer  $permissions  Whether the caller may read every event, for the words of a double booking.
     */
    public function __construct(
        private ClassScheduling $scheduling,
        private PersonRecords $people,
        private EventAnswers $answers,
        private EventAudiences $audiences,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Schedule it.
     *
     * @param  ScheduleClassRequest  $request  The meetings and the area, and the request, which names the caller.
     * @param  Course|CourseForAudience  $courseId  The course the path names.
     * @return CalendarEvent|Refusal A refusal: `malformed` naming the field for a first meeting that starts
     *                               before now, a meeting with no end where the course states no length,
     *                               or meetings that overlap; `unknownReference` naming `courseId` for a
     *                               retired course, or `areaId` for an area not on record or retired;
     *                               `areaClash` naming the event that holds the area, where the caller
     *                               may read it, and its time;
     *                               `eventIncomplete` where the course lacks what publishing needs.
     *
     * @throws \LogicException When no person calls, which the permission step never lets through.
     */
    public function __invoke(ScheduleClassRequest $request, Course|CourseForAudience $courseId): CalendarEvent|Refusal
    {
        $caller = Caller::of($request);
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);
        if ($person === null) {
            throw new \LogicException('events.class.schedule is for a person: the permission step refuses a call without one.');
        }
        $event = $this->scheduling->schedule($person, CourseForAudience::courseOf($courseId), $request->areaId(), $request->meetings(), $request->allowDoubleBooking(), fn (): bool => $this->permissions->holdsForEveryRecord($caller, Permission::EventsEventViewAll) === true);

        return $event instanceof Refusal ? $event : $this->answers->calendar([$event], $this->audiences->viewerOf($caller), $person, byId: true, asking: $caller)[0];
    }
}
