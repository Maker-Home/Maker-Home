<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionReadResources;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Publish a session (docs/design.md EVT-1, EVT-2): it is then on the calendar, and `session.published` is
 * announced. It needs an end still to come, a place and, where a person registers here, a member's
 * price and, unless it is for members, a nonmember's. A private session is never published. One published
 * already is answered as it stands and announces nothing; a published session is never taken back, but
 * canceled.
 *
 * It answers the session as reading it gives it to the caller.
 */
final readonly class PublishSession
{
    /**
     * @param  SessionRepository  $repository  The sessions.
     * @param  SessionReadResources  $resources  The answer, as reading the session gives it to the caller.
     */
    public function __construct(
        private SessionRepository $repository,
        private SessionReadResources $resources,
    ) {}

    /**
     * Publish it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Session  $sessionId  The session the path names.
     * @return SessionResource|Refusal A refusal: `sessionCanceled`; `privateNotPublished`; `sessionEnded`;
     *                                 `sessionIncomplete` naming each thing missing.
     */
    public function __invoke(Request $request, Session $sessionId): SessionResource|Refusal
    {
        $session = $this->repository->publish($sessionId);

        return $session instanceof Refusal ? $session : $this->resources->of([$session], Caller::of($request))[0];
    }
}
