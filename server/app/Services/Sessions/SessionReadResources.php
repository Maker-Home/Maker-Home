<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\People\PersonRepository;
use App\Http\Controllers\Api\Calendar\ReadSession;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;

/**
 * Sessions as reading one gives it to the caller ({@see ReadSession}, docs/design.md API-25, ADM-1), for an
 * session's writes, which answer the session as its read does, and for the check of a write's `If-Match`, which
 * is checked against that answer. A caller who reads every session is answered each whole, with the facts that
 * manage it; any other caller as the calendar answers them. Building the answer stamps no use of a role
 * (PRM-8).
 */
final readonly class SessionReadResources
{
    /**
     * @param  SessionResources  $resources  The calendar's answers.
     * @param  ProgramAudiences  $audiences  Whether the caller is a member, and whether they read every session.
     * @param  PersonRepository  $people  The person signed in.
     */
    public function __construct(
        private SessionResources $resources,
        private ProgramAudiences $audiences,
        private PersonRepository $people,
    ) {}

    /**
     * Sessions a write has just made or changed, each as reading it gives it to the caller.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  Caller  $caller  Who is calling.
     * @param  bool  $submitted  Whether the caller has just submitted the sessions' attendance, and so is told when.
     * @return list<SessionResource> In the order given.
     */
    public function of(array $sessions, Caller $caller, bool $submitted = false): array
    {
        return $this->getResources($sessions, $caller, $this->audiences->readsEverySession($caller), $submitted);
    }

    /**
     * A session as reading it gives it to the caller; null where the read is refused them: a draft or a
     * private session to a caller who does not read every session.
     *
     * @param  Session  $session  The session.
     * @param  Caller  $caller  Who is calling.
     */
    public function readable(Session $session, Caller $caller): ?SessionResource
    {
        $everySession = $this->audiences->readsEverySession($caller);
        if (! $everySession && ($session->published_at === null || $session->private)) {
            return null;
        }

        return $this->getResources([$session], $caller, $everySession)[0];
    }

    /**
     * The answers, each read by its id.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  Caller  $caller  Who is calling.
     * @param  bool  $everySession  Whether the caller reads every session.
     * @param  bool  $submitted  Whether the caller has just submitted the sessions' attendance.
     * @return list<SessionResource> In the order given.
     */
    private function getResources(array $sessions, Caller $caller, bool $everySession, bool $submitted = false): array
    {
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);

        return $this->resources->calendar($sessions, $this->audiences->viewerOf($caller), $person, byId: true, asking: $caller, submitted: $submitted, everySession: $everySession, withOthers: true);
    }
}
