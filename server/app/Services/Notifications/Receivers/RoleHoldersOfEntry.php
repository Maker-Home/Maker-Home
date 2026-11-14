<?php

declare(strict_types=1);

namespace App\Services\Notifications\Receivers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRecords;
use App\Models\People\Person;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\NotificationRoles;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\RecordNames;
use App\Support\System\AlertHandler;
use Psr\Log\LoggerInterface;

/**
 * Who a notification to a role tells (docs/design.md NTF-1, NTF-5, D127, R211, P13): everyone who holds
 * one of the roles the entry names when the hook is worked but the person who caused it, each at every
 * address they have, filled with their own name and the name of the person the hook is about, as
 * `personId` or, for a key, `madeByPersonId` names them, or else of the person who caused it, for a hook
 * about a record that is no person's, such as an outgoing webhook. A hook about a person who no longer
 * stands tells nobody; one that names nobody, caused by no person, names {@see NOBODY_NAMED}. Where the
 * entry names the hook's id of the record it is about, {@see RECORD} is the record's name with that id
 * beside it, as the record's part names it ({@see RecordNames}).
 *
 * An oversight that tells only the overseen is no oversight, so where the roles reach nobody but the
 * person who caused the hook, every other system admin is told. Where nobody else at all can be told,
 * and the person who caused it is one who could be (the one holder of the roles, or the one system admin,
 * as on a new install), they are told, and nothing is a fault. Only where nobody at all can be told is an
 * error logged, which reaches the system faults queue and raises an alert (LOG-5): it names the act by
 * the notification's key and the hook's id, so each such act is an alert of its own.
 */
final readonly class RoleHoldersOfEntry implements NotificationReceivers
{
    /** The parameter that names the person the hook is about. */
    public const string PERSON = 'person';

    /** The parameter that names the record the hook is about. */
    public const string RECORD = 'record';

    /** What a notice names when the hook names no person and no person caused it. */
    public const string NOBODY_NAMED = 'Someone';

    /**
     * @param  NotificationRoles  $roles  Who holds the roles, and the system admins.
     * @param  PersonRecords  $people  The person the hook is about.
     * @param  NoticeValues  $values  The values every notice carries.
     * @param  RecordNames  $names  What the record the hook is about is called.
     * @param  LoggerInterface  $log  Where a notice that reaches nobody is reported.
     */
    public function __construct(
        private NotificationRoles $roles,
        private PersonRecords $people,
        private NoticeValues $values,
        private RecordNames $names,
        private LoggerInterface $log,
    ) {}

    /**
     * Every holder of the entry's roles but the person who caused the hook, or whom R211 turns to.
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
        $holders = $this->roles->holdersOf($entry);
        $told = self::told($holders, $this->roles->systemAdmins(...), $hook->causedByPersonId);
        if ($told === []) {
            $this->log->error('A notice to a role reaches nobody', [
                'notificationKey' => $entry->key,
                'hookId' => $hook->hookId->value,
                AlertHandler::ABOUT => 'notification '.$entry->key.' of hook '.$hook->hookId->value,
            ]);

            return [];
        }
        $record = $entry->namesRecord === null ? null : $this->names->shown($entry->namesRecord, $hook->ids[$entry->namesRecord] ?? '');
        $targets = [];
        foreach ($told as $person) {
            $values = $this->values->of($person, $hook);
            $values[self::PERSON] = $about === null ? self::NOBODY_NAMED : $about->name;
            if ($record !== null) {
                $values[self::RECORD] = $record;
            }
            $targets[] = new NotificationTarget(Recipient::person($person), $values);
        }

        return $targets;
    }

    /**
     * Whom a notice to a role tells (R211): the holders but the person who caused it; else, where the
     * system admins are asked, every system admin but that person; else that person, where they hold the
     * roles or are a system admin, since then they are the only one who could be told; else nobody.
     *
     * @param  list<Person>  $holders  Who holds the roles now and is told.
     * @param  \Closure(): list<Person>  $systemAdmins  The system admins who are told; asked only when the holders are not enough.
     * @param  ?string  $causedBy  The id of the person who caused the hook; null for none.
     * @return list<Person>
     */
    public static function told(array $holders, \Closure $systemAdmins, ?string $causedBy): array
    {
        $others = array_values(array_filter($holders, static fn (Person $person): bool => $person->public_id !== $causedBy));
        if ($others !== []) {
            return $others;
        }
        $admins = $systemAdmins();
        $otherAdmins = array_values(array_filter($admins, static fn (Person $person): bool => $person->public_id !== $causedBy));
        if ($otherAdmins !== []) {
            return $otherAdmins;
        }
        foreach ([...$holders, ...$admins] as $person) {
            if ($person->public_id === $causedBy) {
                return [$person];
            }
        }

        return [];
    }
}
