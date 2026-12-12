<?php

declare(strict_types=1);

namespace App\Listeners\SignIn;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInSessionEnd;
use App\Support\Hooks\HookAnnouncement;

/**
 * Ends a person's browsers' sign-in sessions when their sign-in address changes (docs/design.md SEC-21,
 * MEM-21): the sign-in part's listener on `signInAddress.changed`.
 *
 * Their personal tokens go on, as they do through a change of password (API-18, D177). Where the change
 * the hook names (`signInAddressChangeId`) records the sign-in session the person made it in, that one is
 * kept, since SEC-21 ends every other; a change made for the person by someone else records none, and
 * ends them all. The session is read from the change and never from the hook, which every outside
 * subscriber receives (R89). It ends only the sessions made at or before the hook happened, so a late or
 * retried run never ends one made after the change. The sessions are not live from the change on whether
 * or not this runs ({@see SignInSessionRepository::isLive()}); this records their end. It runs in a worker, as the
 * system, and running it twice ends nothing the first did not.
 */
final readonly class EndSessionsOnSignInAddressChange implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SignInAddressChanged;

    /**
     * @param  PersonRepository  $people  Finds the person.
     * @param  SignInSessionRepository  $sessions  Ends the sessions.
     * @param  SignInAddressRepository  $addresses  Finds the change, and the session it was made in.
     */
    public function __construct(
        private PersonRepository $people,
        private SignInSessionRepository $sessions,
        private SignInAddressRepository $addresses,
    ) {}

    /**
     * End the person's other browsers' sessions.
     *
     * @param  HookAnnouncement  $hook  The hook: its `personId` and its `signInAddressChangeId`.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $personId = $hook->ids['personId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($person === null) {
            return;
        }
        $changeId = $hook->ids['signInAddressChangeId'] ?? null;
        $change = $changeId === null ? null : $this->addresses->findChange($changeId);
        $kept = $change?->sign_in_session_id === null ? null : $this->sessions->findByRowKey($change->sign_in_session_id);
        $this->sessions->endPersonBrowserSessions($person, SignInSessionEnd::SignInAddressChanged, $kept?->person_id === $person->id ? $kept : null, $hook->happenedAt);
    }
}
