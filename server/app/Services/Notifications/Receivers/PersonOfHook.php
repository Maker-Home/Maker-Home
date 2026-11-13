<?php

declare(strict_types=1);

namespace App\Services\Notifications\Receivers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRecords;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * The person a hook is about tells them (docs/design.md MSG-2): the one its `personId` names, or, for a
 * hook that names nobody that way, the person who caused it, as an integration key made or revoked is
 * told to the person who did it. Nobody is told about a person who no longer stands.
 */
final readonly class PersonOfHook implements NotificationReceivers
{
    /**
     * @param  PersonRecords  $people  Finds the person.
     * @param  NoticeValues  $values  The values of the notice.
     */
    public function __construct(
        private PersonRecords $people,
        private NoticeValues $values,
    ) {}

    /**
     * The person, at every address they have.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? $hook->causedByPersonId;
        $person = $personId === null ? null : $this->people->find($personId);

        return $person === null ? [] : [new NotificationTarget(Recipient::person($person), $this->values->of($person, $hook))];
    }
}
