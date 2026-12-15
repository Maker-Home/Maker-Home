<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Requests\Sessions\SetSessionLinksRequest;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRanges;
use App\Services\Sessions\SessionReadResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set the links a session lists of its own (docs/design.md EVT-11, EVT-15): an instructor's slides, a video, each
 * a title and a web address, twenty at most, sent whole, so one call adds, edits, removes and orders them. Whoever
 * manages events sets them, and so does an instructor of the session, for that session alone, while their powers over
 * it last; a key given the permission does too. They are the session's: they stay when its instructors change, and
 * a repeat takes them. Nothing fetches an address, and nothing is announced; each change is in the audit trail.
 * With a range, the links are set on this and following sessions or all sessions of its run as one (EVT-15),
 * replacing each one's, those that have started, are canceled or hold attendance left as they are; the
 * permission is asked of each session, and one refusal for any of them sets none.
 *
 * They are given to the people registered for the session, the guardian of a registrant under 18, its
 * instructors and whoever reads every session, and never to anybody else. It answers the session as reading it
 * gives it to the caller.
 */
final readonly class SetSessionLinks
{
    /**
     * @param  SessionRanges  $ranges  The session, or the range of its run, set.
     * @param  SessionReadResources  $resources  The answer, as reading the session gives it to the caller.
     */
    public function __construct(
        private SessionRanges $ranges,
        private SessionReadResources $resources,
    ) {}

    /**
     * Set them.
     *
     * @param  SetSessionLinksRequest  $request  The links, whole, and which sessions.
     * @param  Session  $sessionId  The session the path names.
     * @return SessionResource|Refusal A refusal: `permissionMissing` for a session of the range whose links the
     *                                 caller may not set; `sessionCanceled`; `invalidArgument` naming `range` for a session
     *                                 of no run, or a range of more than 400 sessions.
     */
    public function __invoke(SetSessionLinksRequest $request, Session $sessionId): SessionResource|Refusal
    {
        $caller = Caller::of($request);
        $set = $this->ranges->setLinks($sessionId, $request->range(), $request->links(), $caller);

        return $set instanceof Refusal ? $set : $this->resources->of([$set], $caller)[0];
    }
}
