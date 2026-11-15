<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Enums\Events\EventAudience;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one event's page (docs/design.md EVT-2, EVT-12, EVT-16): the event as the calendar answers it. A
 * draft and a private event are not found, to every caller. An event for members is refused to a caller
 * outside its audience with `audienceExcludes`, which says who it is for, since its being there is no
 * secret (decision 14 of the plan). No answer names a person or carries an online link.
 */
final readonly class ReadEvent
{
    /**
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Whether the caller is a member, asked once.
     */
    public function __construct(
        private EventAnswers $answers,
        private EventAudiences $audiences,
    ) {}

    /**
     * The event.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal: `notFound` for a draft or a private event;
     *                               `audienceExcludes` for an event for members, to a caller outside it.
     */
    public function __invoke(Request $request, Event $eventId): CalendarEvent|Refusal
    {
        if ($eventId->published_at === null || $eventId->audience === EventAudience::Private) {
            return StandardRefusals::notFound();
        }
        $viewer = $this->audiences->viewerOf(Caller::of($request));
        if ($eventId->audience === EventAudience::Members && $viewer->excluded !== null) {
            return $viewer->excluded;
        }

        return $this->answers->calendar([$eventId], $viewer)[0];
    }
}
