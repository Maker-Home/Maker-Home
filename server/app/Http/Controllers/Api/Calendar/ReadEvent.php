<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one event's page (docs/design.md EVT-2, EVT-12, EVT-16, R402): the event as the calendar answers
 * it. A draft and a private event are not found, to every caller. An event for members is answered to a
 * caller outside its audience in the short form, its id, title, audience and meetings, with the words
 * that say who it is for, since its being there is no secret; nothing else of it is given. A whole answer
 * names the people who teach it, to everyone, and no other person; no answer carries an online link. A
 * whole answer gives the event's terms, and to a signed-in caller what the event is to them: registered,
 * free to register, or what is missing, in the words registering would refuse with, and whether they may
 * take its attendance.
 */
final readonly class ReadEvent
{
    /**
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Whether the caller is a member, asked once.
     * @param  PersonRecords  $people  The person signed in.
     */
    public function __construct(
        private EventAnswers $answers,
        private EventAudiences $audiences,
        private PersonRecords $people,
    ) {}

    /**
     * The event.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal with code `notFound` for a draft or a private event.
     */
    public function __invoke(Request $request, Event $eventId): CalendarEvent|Refusal
    {
        if ($eventId->published_at === null || $eventId->private) {
            return StandardRefusals::notFound();
        }
        $caller = Caller::of($request);
        $viewer = $this->audiences->viewerOf($caller);
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);

        return $this->answers->calendar([$eventId], $viewer, $person, byId: true, asking: $caller)[0];
    }
}
