<?php

declare(strict_types=1);

namespace App\Services\Notifications\Receivers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRecords;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\NotificationRoles;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who a notification to a role tells (docs/design.md NTF-1, NTF-5, D127, P13): everyone who holds one
 * of the roles the entry names when the hook is worked, each at every address they have, filled with
 * their own name and the name of the person the hook is about, as `personId` or, for a key,
 * `madeByPersonId` names them. A hook about a person who no longer stands tells nobody.
 */
final readonly class RoleHoldersOfEntry implements NotificationReceivers
{
    /** The parameter that names the person the hook is about. */
    public const string PERSON = 'person';

    /**
     * @param  NotificationRoles  $roles  Who holds the roles.
     * @param  PersonRecords  $people  The person the hook is about.
     * @param  NoticeValues  $values  The values every notice carries.
     */
    public function __construct(
        private NotificationRoles $roles,
        private PersonRecords $people,
        private NoticeValues $values,
    ) {}

    /**
     * Every holder of the entry's roles.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $aboutId = $hook->ids['personId'] ?? $hook->ids['madeByPersonId'] ?? null;
        $about = $aboutId === null ? null : $this->people->find($aboutId);
        if ($aboutId !== null && $about === null) {
            return [];
        }
        $targets = [];
        foreach ($this->roles->holdersOf($entry) as $holder) {
            $values = $this->values->of($holder, $hook);
            if ($about !== null) {
                $values[self::PERSON] = $about->name;
            }
            $targets[] = new NotificationTarget(Recipient::person($holder), $values);
        }

        return $targets;
    }
}
