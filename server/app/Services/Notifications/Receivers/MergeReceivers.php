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
 * Who a merge tells (docs/design.md MEM-14, MSG-2): the person kept, at every address they have, and,
 * where the merge released a sign-in address, that address too, by email, since it no longer signs in.
 * The released address is read from the record of the change the hook names.
 */
final readonly class MergeReceivers implements NotificationReceivers
{
    /**
     * @param  PersonRecords  $people  Finds the person kept and their address.
     * @param  SignInAddresses  $signIns  Finds the change.
     * @param  NoticeValues  $values  The values of the notice.
     */
    public function __construct(
        private PersonRecords $people,
        private SignInAddresses $signIns,
        private NoticeValues $values,
    ) {}

    /**
     * The person kept, and the address released.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? null;
        $kept = $personId === null ? null : $this->people->find($personId);
        if ($kept === null) {
            return [];
        }
        $values = $this->values->of($kept, $hook);
        $targets = [new NotificationTarget(Recipient::person($kept), $values)];
        $changeId = $hook->ids['signInAddressChangeId'] ?? null;
        $released = $changeId === null ? null : $this->signIns->findChange($changeId)?->previous_address;
        if ($released !== null && mb_strtolower($released) !== mb_strtolower((string) $this->people->email($kept)?->value)) {
            $targets[] = new NotificationTarget(Recipient::personAt($kept, $released), $values);
        }

        return $targets;
    }
}
