<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Requests\Sessions\RepeatSessionRequest;
use App\Http\Resources\Sessions\RepeatedSessions;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionReadResources;
use App\Services\Sessions\SessionRepeats;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Repeat a session as one act (docs/design.md EVT-15) by a recurrence in the calendar standard's terms, daily,
 * weekly on chosen weekdays, monthly by date or by weekday, or yearly, every so many of them, ending after a
 * count or on a day, at most 366 sessions, or never, when the sessions within a number of days of today are made
 * and a daily job makes each next one, on the organization's calendar at the same time of day. The rule is
 * kept on the run's first session. A session in no run starts one, and the last session of a run that is not
 * canceled extends it and replaces its rule, unless that rule never ends; any other session of a run is not repeated. Each repeat is a session of its own, in the state of the one repeated, naming the first session
 * of its run, taught by those who teach it. Every repeat holds the area, and one clash makes none of them
 * unless the caller says to save the double booking anyway. A published session repeats only while somebody
 * teaches it (EVT-18). The idempotency key is required, so a repeat sent twice makes one set.
 *
 * It answers the sessions made, each as reading it gives it to the caller.
 */
final readonly class RepeatSession
{
    /**
     * @param  SessionRepeats  $repeats  Makes the repeats.
     * @param  SessionReadResources  $resources  The answer, as reading the session gives it to the caller.
     */
    public function __construct(
        private SessionRepeats $repeats,
        private SessionReadResources $resources,
    ) {}

    /**
     * Repeat it.
     *
     * @param  RepeatSessionRequest  $request  The recurrence.
     * @param  Session  $sessionId  The session the path names.
     * @return RepeatedSessions|Refusal A refusal: `sessionCanceled`; `sessionIncomplete` for a published class
     *                                  nobody teaches; `unknownReference` for an area, a category or a program
     *                                  retired since; `invalidArgument` naming the part of `recurrence` that does not
     *                                  fit the event or would make more than 366 events, or `recurrence` for an
     *                                  event with a later event in its run or of a run that never ends; `areaClash` naming `recurrence`; `unavailable`
     *                                  where the event's picture, which each repeat begins with a copy of,
     *                                  cannot be read or kept now.
     */
    public function __invoke(RepeatSessionRequest $request, Session $sessionId): RepeatedSessions|Refusal
    {
        $made = $this->repeats->repeat($sessionId, $request->frequency(), $request->repeatInterval(), $request->byDay(), $request->byMonthDay(), $request->sessionCount(), $request->endDay(), $request->allowDoubleBooking());

        return $made instanceof Refusal ? $made : new RepeatedSessions($this->resources->of($made, Caller::of($request)));
    }
}
