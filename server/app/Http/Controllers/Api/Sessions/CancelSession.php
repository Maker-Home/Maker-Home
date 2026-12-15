<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Requests\Sessions\CancelSessionRequest;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRanges;
use App\Services\Sessions\SessionReadResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Cancel a session, with a reason (docs/design.md EVT-8, EVT-15): it frees its area, a published one stays on
 * the calendar, marked canceled with the reason, until it is over, and `session.canceled` is announced for a
 * published one, whose listener cancels and refunds each registration and tells each person, in the worker.
 * One canceled already is answered as it stands. With a range, this and following sessions or all sessions of its
 * run are canceled as one, each as one session is, those that have started, are canceled or hold attendance
 * left as they are, and the run's recurrence ends there.
 *
 * It answers the session as reading it gives it to the caller.
 */
final readonly class CancelSession
{
    /**
     * @param  SessionRanges  $ranges  The session, or the range of its run, canceled.
     * @param  SessionReadResources  $resources  The answer, as reading the session gives it to the caller.
     */
    public function __construct(
        private SessionRanges $ranges,
        private SessionReadResources $resources,
    ) {}

    /**
     * Cancel it.
     *
     * @param  CancelSessionRequest  $request  Why, and which sessions.
     * @param  Session  $sessionId  The session the path names.
     * @return SessionResource|Refusal A refusal: `sessionEnded` for a session that is over, canceled alone;
     *                                 `invalidArgument` naming `range` for a session of no run, or a range of more
     *                                 than 400 sessions.
     */
    public function __invoke(CancelSessionRequest $request, Session $sessionId): SessionResource|Refusal
    {
        $session = $this->ranges->cancel($sessionId, $request->range(), $request->reason());

        return $session instanceof Refusal ? $session : $this->resources->of([$session], Caller::of($request))[0];
    }
}
