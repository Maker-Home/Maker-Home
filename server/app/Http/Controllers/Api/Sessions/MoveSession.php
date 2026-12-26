<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Requests\Sessions\MoveSessionRequest;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRanges;
use App\Services\Sessions\SessionReadResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Move a session (EVT-8, EVT-12, EVT-15, EVT-25): give it another start, end, areas or place, each where sent. A
 * published session moved keeps the move with its reason, which its registrants are told, and announces
 * `session.changed` with the fields that changed; a session that holds attendance keeps its start and its end,
 * and a canceled or ended one moves no more. With a range, this and following sessions or all sessions of its run
 * are moved as one, each by its own distance in days from this one, those that have started, are canceled or hold
 * attendance left as they are.
 *
 * It answers the session as reading it gives it to the caller.
 */
final readonly class MoveSession
{
    /**
     * @param  SessionRanges  $ranges  The session, or the range of its run, moved.
     * @param  SessionReadResources  $resources  The answer, as reading the session gives it to the caller.
     */
    public function __construct(
        private SessionRanges $ranges,
        private SessionReadResources $resources,
    ) {}

    /**
     * Move it.
     *
     * @param  MoveSessionRequest  $request  Its times and place, why, and which sessions.
     * @param  Session  $sessionId  The session the path names.
     * @return SessionResource|Refusal A refusal: `sessionCanceled`; `sessionEnded` for a session that is over;
     *                                 `invalidArgument` naming `reason` for a published session moved with none,
     *                                 or the times or an area at fault; `unknownReference` naming an area not on
     *                                 record; `attendanceTaken` for a session that holds attendance given another
     *                                 start or end; `areaClash`, unless a double booking is allowed;
     *                                 `invalidArgument` naming `range` for a session of no run, or a range of more
     *                                 than 400 sessions.
     */
    public function __invoke(MoveSessionRequest $request, Session $sessionId): SessionResource|Refusal
    {
        $session = $this->ranges->move($sessionId, $request->range(), $request->schedule(), $request->allowDoubleBooking());

        return $session instanceof Refusal ? $session : $this->resources->of([$session], Caller::of($request))[0];
    }
}
