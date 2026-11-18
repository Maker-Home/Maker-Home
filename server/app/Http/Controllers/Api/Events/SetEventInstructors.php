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
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set who teaches an event (docs/design.md EVT-11, PRM-15), called by the Instructors card of an event's
 * admin page when an admin who manages events adds or removes a person: every instructor of a class, or
 * host of another event, eight at most, sent whole, replacing those it had. Any person on record can be
 * named. Being an instructor of a class lets that person take its attendance, and reach nothing of another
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
     */
    public function __construct(
        private PersonRecords $people,
        private EventInstructors $instructors,
        private EventAnswers $answers,
        private EventAudiences $audiences,
    ) {}

    /**
     * Set them.
     *
     * @param  SetEventInstructorsRequest  $request  Who teaches it, whole.
     * @param  Event  $eventId  The event the path names.
     * @return ManagedEvent|Refusal A refusal: `unknownReference` naming the field of a person not on
     *                              record; `eventCanceled`.
     */
    public function __invoke(SetEventInstructorsRequest $request, Event $eventId): ManagedEvent|Refusal
    {
        $people = [];
        foreach ($request->personIds() as $index => $id) {
            $person = $this->people->find($id);
            if (! $person instanceof Person) {
                return EventBook::unknown("personIds.{$index}", 'It names no person on record.');
            }
            $people[] = $person;
        }
        $set = $this->instructors->set($eventId, $people);
        if ($set instanceof Refusal) {
            return $set;
        }

        return $this->answers->managed([$eventId], $this->audiences->viewerOf(Caller::of($request)))[0];
    }
}
