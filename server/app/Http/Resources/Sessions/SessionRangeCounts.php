<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

/**
 * What a cancel or a move of a session would change for each of the three choices of the usual calendars
 * (docs/design.md EVT-15): this session, this and following sessions, or all sessions of its run.
 */
final readonly class SessionRangeCounts
{
    /**
     * @param  SessionRangeCount  $thisSession  The session alone: one session, or none where it is canceled or over.
     * @param  ?SessionRangeCount  $thisAndFollowing  The session and every session of its run that starts after it; null for a session of no run.
     * @param  ?SessionRangeCount  $allSessions  Every session of its run that has not started; null for a session of no run.
     */
    public function __construct(
        public SessionRangeCount $thisSession,
        public ?SessionRangeCount $thisAndFollowing,
        public ?SessionRangeCount $allSessions,
    ) {}
}
