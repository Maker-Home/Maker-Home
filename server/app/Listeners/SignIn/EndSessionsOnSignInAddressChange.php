<?php

declare(strict_types=1);

namespace App\Listeners\SignIn;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRecords;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInSessionEnd;
use App\Support\Hooks\HookAnnouncement;

/**
 * Ends a person's browsers' sign-in sessions when their sign-in address changes (docs/design.md SEC-21,
 * MEM-21): the sign-in part's listener on `signInAddress.changed`.
 *
 * Their personal tokens go on, as they do through a change of password (API-18, D177). Where the hook
 * names the sign-in session the person made the change in (`signInSessionId`), that one is kept, since
 * SEC-21 ends every other; a change made for the person by someone else names none, and ends them all.
 * It ends only the sessions made at or before the hook happened, so a late or retried run never ends one
 * made after the change. It runs in a worker, as the system, and running it twice ends nothing the first
 * did not.
 */
final readonly class EndSessionsOnSignInAddressChange implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SignInAddressChanged;

    /**
     * @param  PersonRecords  $people  Finds the person.
     * @param  SignInSessions  $sessions  Ends the sessions.
     */
    public function __construct(
        private PersonRecords $people,
        private SignInSessions $sessions,
    ) {}

    /**
     * End the person's other browsers' sessions.
     *
     * @param  HookAnnouncement  $hook  The hook: its `personId`, and its `signInSessionId` where the
     *                                  person made the change.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $personId = $hook->ids['personId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($person === null) {
            return;
        }
        $keptId = $hook->ids['signInSessionId'] ?? null;
        $kept = $keptId === null ? null : $this->sessions->find($keptId);
        $this->sessions->endBrowserSessionsOf($person, SignInSessionEnd::SignInAddressChanged, $kept?->person_id === $person->id ? $kept : null, $hook->happenedAt);
    }
}
