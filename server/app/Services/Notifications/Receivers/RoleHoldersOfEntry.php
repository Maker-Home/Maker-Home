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
use Psr\Log\LoggerInterface;

/**
 * Who a notification to a role tells (docs/design.md NTF-1, NTF-5, D127, P13): everyone who holds one
 * of the roles the entry names when the hook is worked, each at every address they have, filled with
 * their own name and the name of the person the hook is about, as `personId` or, for a key,
 * `madeByPersonId` names them, or else of the person who caused it, for a hook about a record that is no
 * person's, such as an outgoing webhook. A hook about a person who no longer stands tells nobody; one
 * that names nobody, caused by no person, names {@see NOBODY_NAMED}. Where the entry names the hook's id of
 * the record it is about, that id fills {@see RECORD}.
 *
 * Where nobody but the person who caused it holds the roles (the role retired, renamed roles left aside,
 * or held by nobody else), an error is logged, which reaches the system faults queue and raises an alert
 * (NTF-5, LOG-5): an oversight that tells only the overseen, or nobody, is a fault.
 */
final readonly class RoleHoldersOfEntry implements NotificationReceivers
{
    /** The parameter that names the person the hook is about. */
    public const string PERSON = 'person';

    /** The parameter that names the record the hook is about, by its id. */
    public const string RECORD = 'record';

    /** What a notice names when the hook names no person and no person caused it. */
    public const string NOBODY_NAMED = 'Someone';

    /**
     * @param  NotificationRoles  $roles  Who holds the roles.
     * @param  PersonRecords  $people  The person the hook is about.
     * @param  NoticeValues  $values  The values every notice carries.
     * @param  LoggerInterface  $log  Where a notice that reaches nobody else is reported.
     */
    public function __construct(
        private NotificationRoles $roles,
        private PersonRecords $people,
        private NoticeValues $values,
        private LoggerInterface $log,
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
        $aboutId = $hook->ids['personId'] ?? $hook->ids['madeByPersonId'] ?? $hook->causedByPersonId;
        $about = $aboutId === null ? null : $this->people->find($aboutId);
        if ($aboutId !== null && $about === null) {
            return [];
        }
        $targets = [];
        $others = 0;
        foreach ($this->roles->holdersOf($entry) as $holder) {
            $values = $this->values->of($holder, $hook);
            $values[self::PERSON] = $about === null ? self::NOBODY_NAMED : $about->name;
            if ($entry->namesRecord !== null) {
                $values[self::RECORD] = $hook->ids[$entry->namesRecord] ?? '';
            }
            $targets[] = new NotificationTarget(Recipient::person($holder), $values);
            $others += $holder->public_id === $hook->causedByPersonId ? 0 : 1;
        }
        if ($others === 0) {
            $this->log->error('A notice to a role reaches nobody but the person who caused it', ['notificationKey' => $entry->key, 'hookId' => $hook->hookId->value, 'holders' => count($targets)]);
        }

        return $targets;
    }
}
