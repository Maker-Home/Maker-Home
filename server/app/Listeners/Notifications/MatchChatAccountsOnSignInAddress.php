<?php

declare(strict_types=1);

namespace App\Listeners\Notifications;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\HookName;
use App\Services\Notifications\ChatAccountMatches;
use App\Support\Hooks\HookAnnouncement;

/**
 * Finds a person's chat accounts by their sign-in address when they gain or change one (docs/design.md
 * SLK-2, D149): the notifications part's listener for `signInAddress.changed`. It runs in a worker, as
 * the system, and running it twice ties nothing the first did not.
 */
final readonly class MatchChatAccountsOnSignInAddress implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SignInAddressChanged;

    /**
     * @param  PersonRecords  $people  Finds the person.
     * @param  ChatAccountMatches  $matches  Asks the transports.
     */
    public function __construct(
        private PersonRecords $people,
        private ChatAccountMatches $matches,
    ) {}

    /**
     * Ask the transports that find accounts about the person's address.
     *
     * @param  HookAnnouncement  $hook  The hook: its `personId`.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $personId = $hook->ids['personId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($person !== null) {
            $this->matches->matchPerson($person);
        }
    }
}
