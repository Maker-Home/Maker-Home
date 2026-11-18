<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Events\SetEventInstructorsRequest;
use App\Http\Resources\Events\ManagedEvent;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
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
 * who may read it. Each change is in the audit trail.
 */
final readonly class SetEventInstructors
{
    /**
     * @param  PersonRecords  $people  Finds each person named.
     * @param  EventInstructors  $instructors  Who teaches each event.
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     * @param  PersonViews  $views  Whether the caller may see each person named.
     */
    public function __construct(
        private PersonRecords $people,
        private EventInstructors $instructors,
        private EventAnswers $answers,
        private EventAudiences $audiences,
        private PersonViews $views,
    ) {}

    /**
     * Set them.
     *
     * @param  SetEventInstructorsRequest  $request  Who teaches it, whole.
     * @param  Event  $eventId  The event the path names.
     * @return ManagedEvent|Refusal A refusal: `unknownReference` naming the field of a person not on
     *                              record, or one the caller may not see who does not teach it already;
     *                              `notCourseInstructor` naming the field of each person named newly
     *                              on a class who is not on its course's list; `eventCanceled`.
     */
    public function __invoke(SetEventInstructorsRequest $request, Event $eventId): ManagedEvent|Refusal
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
        $set = $this->instructors->set($eventId, $people);
        if ($set instanceof Refusal) {
            return $set;
        }

        return $this->answers->managed([$eventId], $this->audiences->viewerOf($caller))[0];
    }
}
