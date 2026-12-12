<?php

declare(strict_types=1);

namespace App\Services\Notifications\Receivers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who a changed sign-in address tells (docs/design.md MSG-2, NTF-9, MEM-21): the person at every address
 * they have, and also the new sign-in address and the old one, each by email, where either is not the
 * address their messages go to, since the old one may be the only one an intruder does not hold. The
 * old address comes first, so a send that fails for another holds it up least. It is read from the
 * record of the change the hook names, where no later edit of the person's details reaches it.
 *
 * A first sign-in address given to a person who had none, on no ID check, tells nobody: that is a new
 * account given its address as it is made (a visitor who joins or registers, an admin added at the
 * command line, a person brought by an import), and nothing that anyone signed in with was changed. A first address an admin gives after an ID check, and
 * every change of an address someone signed in with, tell as above.
 */
final readonly class SignInAddressChangeReceivers implements NotificationReceivers
{
    /**
     * @param  PersonRepository  $people  Finds the person and their address.
     * @param  SignInAddressRepository  $signIns  Finds the change.
     * @param  NoticeValues  $values  The values of the notice.
     */
    public function __construct(
        private PersonRepository $people,
        private SignInAddressRepository $signIns,
        private NoticeValues $values,
    ) {}

    /**
     * The person, the new address and the old one.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($person === null) {
            return [];
        }
        $values = $this->values->of($person, $hook);
        $changeId = $hook->ids['signInAddressChangeId'] ?? null;
        $change = $changeId === null ? null : $this->signIns->findChange($changeId);
        if ($change !== null && $change->person_id === $person->id && $change->previous_address === null && $change->sign_in_address_check_id === null) {
            return [];
        }
        $targets = [];
        $told = [mb_strtolower((string) $this->people->getEmail($person)?->value)];
        // A first sign-in address moves nothing, so the address on record is told too, confirmed or not (MEM-21).
        foreach ($change === null || $change->person_id !== $person->id ? [] : [$change->previous_address ?? $this->people->getMessageEmail($person)?->value, $change->address] as $address) {
            if ($address !== null && ! in_array(mb_strtolower($address), $told, true)) {
                $targets[] = new NotificationTarget(Recipient::personAt($person, $address), $values);
                $told[] = mb_strtolower($address);
            }
        }

        return [...$targets, new NotificationTarget(Recipient::person($person), $values)];
    }
}
