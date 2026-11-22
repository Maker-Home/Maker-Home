<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Events\SetEventInstructorsRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRanges;
use App\Services\Events\EventReadAnswers;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set who teaches an event (docs/design.md EVT-11, PRM-15), called by the Instructors card of an event's
 * admin page when an admin who manages events adds or removes a person: every instructor of a class, or
 * host of another event, eight at most, sent whole, replacing those it had. A class's instructors come
 * from its course's list: a person named newly who is not on it is refused, and one named already stays
 * without being asked again. Any person on record can host an event with no course. A person the caller
 * may not see is answered as one not on record, unless they teach the event already (SEC-10). Being an
 * instructor of a class lets that person take its attendance, and reach nothing of another
 * class; a person taken off it reaches it no more at once. A class's page names its instructors to everyone
 * who may read it. Each change is in the audit trail. With a range, the list is set on this and following
 * events or all events of its run as one (EVT-15), replacing each one's, those that have started, are
 * canceled or hold attendance left as they are; one refusal for any of them sets none.
 *
 * It answers the event as reading it gives it to the caller.
 */
final readonly class SetEventInstructors
{
    /**
     * @param  PersonRecords  $people  Finds each person named.
     * @param  EventInstructors  $instructors  Who teaches each event.
     * @param  EventRanges  $ranges  The event, or the range of its run, set.
     * @param  EventReadAnswers  $answers  The answer, as reading the event gives it to the caller.
     * @param  PersonViews  $views  Whether the caller may see each person named.
     */
    public function __construct(
        private PersonRecords $people,
        private EventInstructors $instructors,
        private EventReadAnswers $answers,
        private PersonViews $views,
        private EventRanges $ranges,
    ) {}

    /**
     * Set them.
     *
     * @param  SetEventInstructorsRequest  $request  Who teaches it, whole, and which events.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal: `unknownReference` naming the field of a person not on
     *                               record, or one the caller may not see who does not teach it already;
     *                               `notCourseInstructor` naming the field of each person named newly
     *                               on a class who is not on any of the events' courses' lists;
     *                               `eventCanceled`; `malformed` naming `range` for an event of no run, or a
     *                               range of more than 400 events.
     */
    public function __invoke(SetEventInstructorsRequest $request, Event $eventId): CalendarEvent|Refusal
    {
        $caller = Caller::of($request);
        $people = [];
        $teaching = null;
        foreach ($request->personIds() as $index => $id) {
            $person = $this->people->find($id);
            // A person the caller may not see is answered as nobody, unless they teach it already, so the
            // list can be sent back whole (SEC-10).
            if ($person instanceof Person && ! $this->views->mayName($person, $caller)) {
                $teaching ??= array_map(static fn (Person $teacher): int => $teacher->id, $this->instructors->of([$eventId])[$eventId->id] ?? []);
                $person = in_array($person->id, $teaching, true) ? $person : null;
            }
            if (! $person instanceof Person) {
                return EventBook::unknown("personIds.{$index}", 'It names no person on record.');
            }
            $people[] = $person;
        }
        $set = $this->ranges->setInstructors($eventId, $request->range(), $people);

        return $set instanceof Refusal ? $set : $this->answers->of([$set], $caller)[0];
    }
}
