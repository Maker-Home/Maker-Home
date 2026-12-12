<?php

declare(strict_types=1);

namespace App\Listeners\Notifications;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Services\Notifications\ChatAccountMatches;
use App\Support\Hooks\HookAnnouncement;

/**
 * Finds a person's chat accounts by their sign-in address when they gain or change one (docs/design.md
 * SLK-2, D149, R206, MEM-21): the notifications part's listener for `signInAddress.changed`. It runs in a
 * worker, as the system, and running it twice ties nothing the first did not. Where the change undoes an
 * earlier one, or an admin made it for the person on an ID check, the person's matches are untied first,
 * since the address that found them is taken back or put right, and the account may be that of whoever
 * moved the address; the new address is then asked about. Otherwise a match is replaced by what the new
 * address finds, or untied where it finds the person none of their own. A transport that could not be
 * asked fails the job, so it is tried again, only where the person holds a match there that the new
 * address may replace; a person with no account there is left to the run.
 */
final readonly class MatchChatAccountsOnSignInAddress implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SignInAddressChanged;

    /**
     * @param  PersonRepository  $people  Finds the person.
     * @param  ChatAccountMatches  $matches  Asks the transports.
     * @param  SignInAddressRepository  $addresses  Finds the change the hook names.
     */
    public function __construct(
        private PersonRepository $people,
        private ChatAccountMatches $matches,
        private SignInAddressRepository $addresses,
    ) {}

    /**
     * Ask the transports that find accounts about the person's address.
     *
     * @param  HookAnnouncement  $hook  The hook: its `personId` and its `signInAddressChangeId`.
     *
     * @throws \RuntimeException When a transport at which the person holds a match could not be asked now,
     *                           so the job is tried again.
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
        if ($change !== null && $change->person_id === $person->id && ($change->undoes_sign_in_address_change_id !== null || $change->sign_in_address_check_id !== null)) {
            $this->matches->forgetMatches($person);
        }
        if ($this->matches->matchPerson($person) === null) {
            throw new \RuntimeException('A chat transport at which the person holds a match could not be asked now; the job is tried again.');
        }
    }
}
