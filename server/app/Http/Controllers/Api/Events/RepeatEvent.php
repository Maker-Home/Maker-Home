<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\RepeatEventRequest;
use App\Http\Resources\Events\RepeatedEvents;
use App\Models\Events\Event;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventRepeats;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Repeat an event as one act (docs/design.md EVT-15): every one to eight weeks, or each month on the same
 * numbered weekday or on the last such weekday, one to 52 times, on the organization's calendar at the same
 * time of day. Each repeat is an event of its own, in the state of the one repeated, naming the first event
 * of its run, taught by those who teach it. Every repeat holds the area, and one clash makes none of them
 * unless the caller says to save the double booking anyway. A published class repeats only while somebody
 * teaches it (EVT-18). The idempotency key is required, so a repeat sent twice makes one set.
 */
final readonly class RepeatEvent
{
    /**
     * @param  EventRepeats  $repeats  Makes the repeats.
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     */
    public function __construct(
        private EventRepeats $repeats,
        private EventAnswers $answers,
        private EventAudiences $audiences,
    ) {}

    /**
     * Repeat it.
     *
     * @param  RepeatEventRequest  $request  The pattern and how many times.
     * @param  Event  $eventId  The event the path names.
     * @return RepeatedEvents|Refusal A refusal: `eventCanceled`; `eventIncomplete` for an event with no
     *                                meeting, or a published class nobody teaches; `unknownReference` for an area, a category or a course
     *                                retired since; `malformed` naming `pattern` for a fifth weekday
     *                                repeated as the same one; `areaClash` naming `pattern`; `unavailable`
     *                                where the event's picture, which each repeat begins with a copy of,
     *                                cannot be read or kept now.
     */
    public function __invoke(RepeatEventRequest $request, Event $eventId): RepeatedEvents|Refusal
    {
        $made = $this->repeats->repeat($eventId, $request->pattern(), $request->weeks(), $request->times(), $request->allowDoubleBooking());

        return $made instanceof Refusal ? $made : new RepeatedEvents($this->answers->managed($made, $this->audiences->viewerOf(Caller::of($request))));
    }
}
