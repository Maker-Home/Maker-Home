<?php

declare(strict_types=1);

namespace App\Listeners\Notifications;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\HookName;
use App\Services\Notifications\ChatAccountMatches;
use App\Support\Hooks\HookAnnouncement;

/**
 * Finds a person's chat accounts by their sign-in address when they gain or change one (docs/design.md
 * SLK-2, D149, R206, MEM-21): the notifications part's listener for `signInAddress.changed`. It runs in a
 * worker, as the system, and running it twice ties nothing the first did not. Where the change undoes an
 * earlier one, the person's matches are untied first, since the address that found them is taken back
 * and the account may be that of whoever made the change; the restored address is then asked about. A
 * transport that could not be asked fails the job, so it is tried again.
 */
final readonly class MatchChatAccountsOnSignInAddress implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SignInAddressChanged;

    /**
     * @param  PersonRecords  $people  Finds the person.
     * @param  ChatAccountMatches  $matches  Asks the transports.
     * @param  SignInAddresses  $addresses  Finds the change the hook names.
     */
    public function __construct(
        private PersonRecords $people,
        private ChatAccountMatches $matches,
        private SignInAddresses $addresses,
    ) {}

    /**
     * Ask the transports that find accounts about the person's address.
     *
     * @param  HookAnnouncement  $hook  The hook: its `personId` and its `signInAddressChangeId`.
     *
     * @throws \RuntimeException When a transport could not be asked now, so the job is tried again.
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
        if ($change?->undoes_sign_in_address_change_id !== null && $change->person_id === $person->id) {
            $this->matches->forgetMatches($person);
        }
        if ($this->matches->matchPerson($person) === null) {
            throw new \RuntimeException('A chat transport that finds accounts could not be asked now; the job is tried again.');
        }
    }
}
