<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Services\Notifications\NoticeValues;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who a reset second factor is told to besides the person (docs/design.md SEC-61, NTF-5): everyone who
 * holds the global admin permission through a role when the hook is worked, the one who reset it
 * included, each filled with their own name and the name of the person whose factor was reset. Nobody is
 * told about a person who no longer stands.
 */
final readonly class ResetToSystemAdmins implements NotificationReceivers
{
    /**
     * @param  PersonRepository  $people  Finds the person whose factor was reset.
     * @param  RoleGrantReader  $holdings  Who holds the global admin permission.
     * @param  NoticeValues  $values  The values every notice carries.
     */
    public function __construct(
        private PersonRepository $people,
        private RoleGrantReader $holdings,
        private NoticeValues $values,
    ) {}

    /**
     * Every system admin, at every address they have.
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
        $targets = [];
        foreach ($this->holdings->holders(Permission::SystemGlobalAdmin) as $holding) {
            $targets[] = new NotificationTarget(Recipient::person($holding->person), [...$this->values->of($holding->person, $hook), 'person' => $person->display_name]);
        }

        return $targets;
    }
}
