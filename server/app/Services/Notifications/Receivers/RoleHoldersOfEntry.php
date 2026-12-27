<?php

declare(strict_types=1);

namespace App\Services\Notifications\Receivers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Models\People\Person;
use App\Services\Notifications\ChannelChoice;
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
 * Who a notification to a role tells (NTF-1, NTF-5, SEC-59, P13): everyone who holds
 * one of the roles the entry names when the hook is worked but the person who caused it, each at every
 * address they have, and, for a notice that goes everywhere, by email at the address they sign in with as well, where
 * their messages go to another, filled with their own name and the name of the person the hook is about, as
 * `personId` or, for a key, `madeByPersonId` names them, or else of the person who caused it, for a hook
 * about a record that is no person's, such as an outgoing webhook. A person whose record was merged into
 * another by the time the hook is worked is named as the person kept (MEM-14); one who cannot be found at
 * all is said at warning and named {@see NOBODY_NAMED}; a hook that names nobody and was caused by no
 * person names {@see NOBODY_NAMED} too, and the notice still goes. Where the entry names the hook's id
 * of the record it is about, {@see RECORD} is the record's name with that id beside it, as the record's
 * part names it ({@see RecordNames}).
 *
 * An oversight that tells only the overseen is no oversight, and one that reaches nobody is none either.
 * Every holder of the roles but the person who caused the hook is told; where none of them can be reached
 * on the entry's channels by what the system sends by itself ({@see ChannelChoice::reaches()}: no address,
 * or only one on the do-not-send list), the other system admins who can be are told as well; where none
 * of those can be either, the person who caused it is, when they could be told (they hold the roles or are
 * a system admin, as the one admin of a new install is) and can be reached, and nothing is a fault. Only
 * where nobody at all can be reached is an error logged, which reaches the system faults list and raises
 * an alert (LOG-5): it names the act by the notification's key and the hook's id, so each such act is an
 * alert of its own.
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
     * @param  PersonRepository  $people  The person the hook is about.
     * @param  NoticeValues  $values  The values every notice carries.
     * @param  RecordNames  $names  What the record the hook is about is called.
     * @param  LoggerInterface  $log  Where a notice that reaches nobody is reported.
     * @param  ChannelChoice  $channels  Whether a person can be reached.
     * @param  PersonOfHook  $person  Tells a holder at each of their addresses, for a notice that goes everywhere.
     */
    public function __construct(
        private NotificationRoles $roles,
        private PersonRepository $people,
        private NoticeValues $values,
        private RecordNames $names,
        private LoggerInterface $log,
        private ChannelChoice $channels,
        private PersonOfHook $person,
    ) {}

    /**
     * Every holder of the entry's roles but the person who caused the hook, and whom NTF-5 turns to.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $about = $this->about($entry, $hook);
        $holders = $this->roles->holdersOf($entry);
        $reaches = function (Person $person) use ($entry): bool {
            foreach ($entry->channels as $channel) {
                if ($this->channels->reaches($channel, Recipient::person($person))) {
                    return true;
                }
            }

            return false;
        };
        [$told, $reached] = self::told($holders, $this->roles->systemAdmins(...), $hook->causedByPersonId, $reaches);
        if (! $reached) {
            $this->log->error('A notice to a role reaches nobody', [
                'notificationKey' => $entry->key,
                'hookId' => $hook->hookId->value,
                AlertHandler::ABOUT => 'notification '.$entry->key.' of hook '.$hook->hookId->value,
            ]);
        }

        return $this->targetsOf($entry, $hook, $told, $about);
    }

    /**
     * Whom a notice to a role tells (NTF-5), and whether any of them can be reached: every holder but the
     * person who caused it; with them, where none of them can be reached, the other system admins who can
     * be, asked only then; else, with them, that person, where they hold the roles or are a system admin
     * and can be reached.
     *
     * @param  list<Person>  $holders  Who holds the roles now and is told.
     * @param  \Closure(): list<Person>  $systemAdmins  The system admins who are told; asked only when the holders are not enough.
     * @param  ?string  $causedBy  The id of the person who caused the hook; null for none.
     * @param  \Closure(Person): bool  $reaches  Whether a person can be reached on the notice's channels.
     * @return array{0: list<Person>, 1: bool} Who is told, and whether any of them can be reached.
     */
    public static function told(array $holders, \Closure $systemAdmins, ?string $causedBy, \Closure $reaches): array
    {
        $others = array_values(array_filter($holders, static fn (Person $person): bool => $person->public_id !== $causedBy));
        if (array_filter($others, $reaches) !== []) {
            return [$others, true];
        }
        $admins = $systemAdmins();
        $told = array_map(static fn (Person $person): string => $person->public_id, $others);
        $otherAdmins = array_values(array_filter($admins, static fn (Person $person): bool => $person->public_id !== $causedBy && ! in_array($person->public_id, $told, true) && $reaches($person)));
        if ($otherAdmins !== []) {
            return [[...$others, ...$otherAdmins], true];
        }
        foreach ([...$holders, ...$admins] as $person) {
            if ($person->public_id === $causedBy && $reaches($person)) {
                return [[...$others, $person], true];
            }
        }

        return [$others, false];
    }

    /**
     * The person the hook is about, as their record stands now: the person kept, for one merged into
     * another; null where the hook names nobody, or nobody can be found, which is said.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    private function about(NotificationEntry $entry, HookAnnouncement $hook): ?Person
    {
        $aboutId = $hook->ids['personId'] ?? $hook->ids['madeByPersonId'] ?? $hook->causedByPersonId;
        if ($aboutId === null) {
            return null;
        }
        $about = $this->people->find($aboutId) ?? $this->people->find($this->people->resolveMergedIds([$aboutId])[$aboutId] ?? '');
        if ($about === null) {
            $this->log->warning('The person a notice to a role is about cannot be found; the notice names nobody', [
                'notificationKey' => $entry->key,
                'hookId' => $hook->hookId->value,
            ]);
        }

        return $about;
    }

    /**
     * Each person told, with their values.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     * @param  list<Person>  $told  Who is told.
     * @param  ?Person  $about  The person the hook is about; null for nobody named.
     * @return list<NotificationTarget>
     */
    private function targetsOf(NotificationEntry $entry, HookAnnouncement $hook, array $told, ?Person $about): array
    {
        $record = $entry->namesRecord === null ? null : $this->names->shown($entry->namesRecord, $hook->ids[$entry->namesRecord] ?? '');
        $targets = [];
        foreach ($told as $person) {
            $values = $this->values->of($person, $hook);
            $values[self::PERSON] = $about === null ? self::NOBODY_NAMED : $about->display_name;
            if ($record !== null) {
                $values[self::RECORD] = $record;
            }
            // A notice that goes everywhere reaches the address they sign in with as well (NTF-9).
            array_push($targets, ...($entry->everywhere ? $this->person->of($person, $values) : [new NotificationTarget(Recipient::person($person), $values)]));
        }

        return $targets;
    }
}
