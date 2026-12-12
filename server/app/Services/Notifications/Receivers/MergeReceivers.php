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
 * Who a merge tells (docs/design.md MEM-14, MSG-2, NTF-9): the person kept, at every address they have;
 * and, each by email and each once, the address the merge released and the one it kept, as the record
 * of the change the hook names holds them, and the address the person kept signs in with now, which a
 * merge of a record with a sign-in into one with none hands over without any change record. Whichever
 * record's sign-in was kept, both sign-in addresses are told, the released one first, since it no
 * longer signs in and may be the only one an intruder does not hold.
 */
final readonly class MergeReceivers implements NotificationReceivers
{
    /**
     * @param  PersonRepository  $people  Finds the person kept and their address.
     * @param  SignInAddressRepository  $signIns  Finds the change and the address kept.
     * @param  NoticeValues  $values  The values of the notice.
     */
    public function __construct(
        private PersonRepository $people,
        private SignInAddressRepository $signIns,
        private NoticeValues $values,
    ) {}

    /**
     * The person kept, the address released, the address kept.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? null;
        $kept = $personId === null ? null : $this->people->find($personId);
        if ($kept === null) {
            return [];
        }
        $values = $this->values->of($kept, $hook);
        $changeId = $hook->ids['signInAddressChangeId'] ?? null;
        $change = $changeId === null ? null : $this->signIns->findChange($changeId);
        $targets = [];
        $told = [mb_strtolower((string) $this->people->getEmail($kept)?->value)];
        // A sign-in handed over with no change moves nothing, so the address on record is told too, confirmed or not (MEM-21).
        foreach ([$change?->previous_address, $change?->address, $this->signIns->findForPerson($kept)?->value, $change === null ? $this->people->getMessageEmail($kept)?->value : null] as $address) {
            if ($address !== null && ! in_array(mb_strtolower($address), $told, true)) {
                $targets[] = new NotificationTarget(Recipient::personAt($kept, $address), $values);
                $told[] = mb_strtolower($address);
            }
        }

        return [...$targets, new NotificationTarget(Recipient::person($kept), $values)];
    }
}
