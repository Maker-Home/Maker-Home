<?php

declare(strict_types=1);

namespace App\Services\Notifications\Receivers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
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
 */
final readonly class SignInAddressChangeReceivers implements NotificationReceivers
{
    /**
     * @param  PersonRecords  $people  Finds the person and their address.
     * @param  SignInAddresses  $signIns  Finds the change.
     * @param  NoticeValues  $values  The values of the notice.
     */
    public function __construct(
        private PersonRecords $people,
        private SignInAddresses $signIns,
        private NoticeValues $values,
    ) {}

    /**
     * The person, the new address and the old one.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($person === null) {
            return [];
        }
        $values = $this->values->of($person, $hook);
        $changeId = $hook->ids['signInAddressChangeId'] ?? null;
        $change = $changeId === null ? null : $this->signIns->findChange($changeId);
        $targets = [];
        $told = [mb_strtolower((string) $this->people->email($person)?->value)];
        foreach ($change === null || $change->person_id !== $person->id ? [] : [$change->previous_address, $change->address] as $address) {
            if ($address !== null && ! in_array(mb_strtolower($address), $told, true)) {
                $targets[] = new NotificationTarget(Recipient::personAt($person, $address), $values);
                $told[] = mb_strtolower($address);
            }
        }

        return [...$targets, new NotificationTarget(Recipient::person($person), $values)];
    }
}
