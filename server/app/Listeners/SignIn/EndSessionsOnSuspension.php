<?php

declare(strict_types=1);

namespace App\Listeners\SignIn;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInSessionEnd;
use App\Support\Hooks\HookAnnouncement;

/**
 * Ends every sign-in session of a person who is suspended, their personal tokens included (docs/design.md
 * MEM-10, SEC-21, API-18): the sign-in part's listener on `membership.suspended`.
 *
 * A suspended person's tokens are refused from the moment of the suspension whether or not this has
 * run, because a session is live only while its person is not suspended, and a session made before the
 * suspension began is not live after it is lifted either; this records the end on each session. It ends
 * only the sessions made at or before the hook happened, so a late or retried run never ends one made
 * after the suspension was lifted. It runs in a worker, as the system, and running it twice ends nothing
 * the first did not.
 */
final readonly class EndSessionsOnSuspension implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::MembershipSuspended;

    /**
     * @param  PersonRepository  $people  Finds the person.
     * @param  SignInSessionRepository  $sessions  Ends the sessions.
     */
    public function __construct(
        private PersonRepository $people,
        private SignInSessionRepository $sessions,
    ) {}

    /**
     * End the suspended person's sessions.
     *
     * @param  HookAnnouncement  $hook  The hook; its `personId` is the person's public id.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $personId = $hook->ids['personId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($person !== null) {
            $this->sessions->endPersonSessions($person, SignInSessionEnd::Suspended, $hook->happenedAt);
        }
    }
}
