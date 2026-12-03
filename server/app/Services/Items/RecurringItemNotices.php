<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Items\RecurringItemState;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Support\Items\RecurringItemView;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SequenceStep;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;
use App\Support\System\SystemSettings;

/**
 * The notices of holdings of extra items (docs/design.md MSG-2, SVC-2, SVC-6): to the holder, a
 * item taken, or taken with its unit assigned, which says which unit and where, and, for one the holder
 * took or bought themselves and that is included with nothing, how it is stopped at any time
 * ({@see RecurringItemStopSentences}); a holding that will
 * expire soon and will not renew; one that expired; and one that is no longer included with what it was
 * included with (SVC-11), so it is the holder's until its grace ends. Each is sent by a job the part pushes in the
 * transaction that caused it, so a change rolled back tells nobody, and checks when it is sent that its
 * reason still holds: a take undone since tells nothing, nor does a holding renewed or ended since it was
 * found expiring or expired, nor one covered again since it was found no longer included. None may be switched off, as each is about the holder's own money or their
 * things in the building (NTF-3). The notifier sends nothing twice for one cause.
 *
 * A holder whose unit is to be cleared is told by the sequence `item.unitToClear` (SVC-15, NTF-4), anchored
 * to the unit's clear-by day: at once, a week before that day and on it, each step asking first that the unit
 * is still to be cleared ({@see UnitStillToClear}), so a renewal or a confirmation that the unit is empty
 * tells nothing more. The organization writes its own storage rules into the wording, which is a setting
 * (NTF-3). Every notice to a holder keeps the holding's id among its plain parameters, so the messages about
 * one holding are found ({@see RecurringItemMessages}).
 *
 * Admins are told at expiry by a notice to a role (NTF-5): the hook `recurringItem.expired` tells every holder of
 * the starting role that works the queue of expired items, found by the key it keeps (R108), with the
 * holder's name and the holding, its item and its unit; the item then waits in that queue until the
 * unit is found empty or the holding is paid for.
 */
final readonly class RecurringItemNotices
{
    /** An item taken, with no unit. */
    public const string TAKEN = 'item.taken';

    /** An item taken, with its unit assigned. */
    public const string UNIT_ASSIGNED = 'item.unitAssigned';

    /** A holding that will expire soon and will not renew. */
    public const string EXPIRING = 'item.expiring';

    /** A holding that expired, to its holder. */
    public const string EXPIRED = 'item.expired';

    /**
     * A holding no longer included with what it was included with, to its holder: sent once for its last
     * paid day when its due day finds no room for it, whatever the holder's standing, as when a row was
     * lowered, taken off, or its units all taken; only a membership in grace on the row's plan holds it
     * back, and it is looked at again.
     */
    public const string NO_LONGER_INCLUDED = 'item.noLongerIncluded';

    /** A unit to be cleared by a day, to its holder: the notice and the sequence that sends it. */
    public const string UNIT_TO_CLEAR = 'item.unitToClear';

    /** A holding that expired, to the role that works the queue of expired items. */
    public const string EXPIRED_FOR_ADMINS = 'item.expiredForAdmins';

    /** The name of the value that says how a holding is stopped. */
    public const string STOP = 'stop';

    /** The words before the way a holding is stopped. */
    public const string STOP_LEAD = 'You can stop it at any time';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [self::STOP => self::STOP_LEAD.' by signing in at https://members.example.org'.RecurringItemStopSentences::STORE_PATH.'.', 'name' => 'Sample Person', 'organization' => 'Organization name', 'service' => 'Sample service, by the year', 'unit' => 'T-12', 'location' => 'the tote rack', 'paidThrough' => 'the last day paid for', 'includedWith' => 'Sample plan', 'graceEndsOn' => 'the last day of its grace', 'clearBy' => 'the day to clear it by', 'recurringItemId' => 'h4Tq9ZsLw2RxK7nVb5McJp'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  RecurringItemReader  $reader  The holding as it stands when the notice is sent.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  MembershipDays  $days  Today.
     * @param  IncludedUnits  $included  What a holding was included with, and whether it still is.
     * @param  RecurringItemStopSentences  $stopping  The sentence that says how a holding is stopped.
     */
    public function __construct(
        private Notifier $notifier,
        private RecurringItemReader $reader,
        private SettingsReader $settings,
        private MembershipDays $days,
        private IncludedUnits $included,
        private RecurringItemStopSentences $stopping,
    ) {}

    /**
     * The seven, as the catalogue of notifications holds them: six to the holder and one to a role.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::toHolder(self::TAKEN, 'Your {service} with {organization}',
                'Hello {name}. You now have {service} with {organization}, paid through {paidThrough}. {stop}', [self::STOP]),
            self::toHolder(self::UNIT_ASSIGNED, 'Your unit for {service} with {organization}',
                'Hello {name}. You now have {service} with {organization}. Your unit is {unit}, at {location}, paid through {paidThrough}. {stop}', [self::STOP]),
            self::toHolder(self::EXPIRING, 'Your {service} with {organization} ends soon',
                'Hello {name}. Your {service} with {organization} is paid through {paidThrough} and will not renew. Please clear out anything of yours before then.'),
            self::toHolder(self::EXPIRED, 'Your {service} with {organization} has expired',
                'Hello {name}. Your {service} with {organization} was paid through {paidThrough} and has expired. To keep it, ask the membership team to renew it.'),
            self::toHolder(self::NO_LONGER_INCLUDED, 'Your {service} with {organization} is no longer included',
                'Hello {name}. {service} was included with {includedWith}. It is no longer included, so it is yours until {graceEndsOn}. To keep it, pay for it on the Store page. Otherwise, please clear out anything of yours by then.'),
            self::toHolder(self::UNIT_TO_CLEAR, 'Please clear unit {unit} by {clearBy}',
                'Hello {name}. Your {service} with {organization} has ended, and unit {unit} at {location} is to be cleared by {clearBy}. Anything left after that day is dealt with under the organization\'s storage rules.', [], UnitStillToClear::class),
            self::toAdmins(),
        ];
    }

    /**
     * The sequence that tells a holder to clear a unit (SVC-15): anchored to the unit's clear-by day, its
     * steps at once, a week before that day and on it, each on more channels than the first.
     *
     * @return list<NotificationSequence>
     */
    public static function sequences(): array
    {
        return [
            new NotificationSequence(self::UNIT_TO_CLEAR, UnitToClearReceivers::class, [
                new SequenceStep(0, self::UNIT_TO_CLEAR, [Channel::Email]),
                new SequenceStep(null, self::UNIT_TO_CLEAR, [Channel::Email, Channel::ChatDirectMessage], 7),
                new SequenceStep(null, self::UNIT_TO_CLEAR, [Channel::Email, Channel::ChatDirectMessage], 0),
            ], anchored: true),
        ];
    }

    /**
     * Send one notice about a holding, where its reason still holds.
     *
     * @param  string  $key  One of the five keys.
     * @param  string  $holdingId  The holding's public id.
     * @return bool Whether it was handed to the notifier: false for a holding gone, a take undone, and a
     *              holding that no longer stands as the notice says.
     *
     * @throws \LogicException For a key that is not one of the five, or a transaction open.
     */
    public function send(string $key, string $holdingId): bool
    {
        if (! in_array($key, [self::TAKEN, self::UNIT_ASSIGNED, self::EXPIRING, self::EXPIRED, self::NO_LONGER_INCLUDED], true)) {
            throw new \LogicException("The holdings send no notice {$key}.");
        }
        $holding = $this->reader->find($holdingId);
        if ($holding === null || $holding->isUndone()) {
            return false;
        }
        $view = $this->reader->view($holding);
        if (! $this->stillHolds($key, $view)) {
            return false;
        }
        $includedWith = ($this->included->includedWith([$view])[$view->holding->id] ?? null)?->name();
        $parameters = [
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'service' => $view->words(),
            'unit' => $view->unit->number ?? 'none',
            'location' => $view->unit->location ?? 'none',
            'paidThrough' => $view->facts->paidThrough ?? 'not yet paid',
            'includedWith' => $includedWith ?? 'none',
            'graceEndsOn' => $view->facts->graceEndsOn() ?? 'not yet paid',
            'recurringItemId' => $view->holding->public_id,
            // Only one the holder took or bought themselves, included with nothing, is theirs to stop.
            self::STOP => $holding->assigned_by_person_id === null && $includedWith === null ? $this->stopping->sentence($holding, $view->holder, self::STOP_LEAD) : '',
        ];
        $this->notifier->send($key, new NotificationTarget(Recipient::person($view->holder), ['name' => $view->holder->display_name, ...$parameters]), $key.'.'.$holdingId.'.'.($view->facts->paidThrough ?? 'unpaid'));

        return true;
    }

    /**
     * Whether a holding still stands as a notice says.
     *
     * @param  string  $key  The notice.
     * @param  RecurringItemView  $view  The holding.
     */
    private function stillHolds(string $key, RecurringItemView $view): bool
    {
        $state = $view->stateOn($this->days->today());

        return match ($key) {
            self::TAKEN, self::UNIT_ASSIGNED => $view->facts->paidThrough !== null,
            self::EXPIRING => $state === RecurringItemState::Active,
            // Still included, not covered again since, and not ended.
            self::NO_LONGER_INCLUDED => $state === RecurringItemState::Grace && $this->included->isIncluded($view),
            default => $state === RecurringItemState::Expired,
        };
    }

    /**
     * The notice to the role that works the queue of expired items, caused by the hook `recurringItem.expired`.
     *
     * @throws \LogicException When that role is no starting role with a key.
     */
    private static function toAdmins(): NotificationEntry
    {
        $subject = 'The {record} of {person} has expired';
        $body = 'Hello {name}. The {record} of {person} with {organization} has expired, and its unit is still held. Please check the unit, and confirm it empty once it is cleared.';

        return new NotificationEntry(
            key: self::EXPIRED_FOR_ADMINS,
            hook: HookName::RecurringItemExpired,
            receivers: RoleHoldersOfEntry::class,
            audience: Audience::Role,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: [...NoticeValues::SAMPLES, RoleHoldersOfEntry::PERSON => 'Another Person', RoleHoldersOfEntry::RECORD => 'Sample service, by the year, unit T-12 (h4Tq9ZsLw2RxK7nVb5McJp)'],
            startingRoleKeys: [StartingRoles::keyOf(QueueKey::ExpiredItems->startingRole()) ?? throw new \LogicException('The role that works the queue of expired services is a starting role with a key.')],
            typedParameters: [...NoticeValues::TYPED, RoleHoldersOfEntry::PERSON => 'A person', RoleHoldersOfEntry::RECORD => 'holding named on its page'],
            namesRecord: 'recurringItemId',
            // A donation that expires holds no unit to find empty.
            onlyWhen: ['donation' => false],
        );
    }

    /**
     * One notice to a holder, by email or a direct chat message.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     * @param  list<string>  $carried  The parameters every message of it carries, whatever its wording.
     * @param  ?class-string<UnitStillToClear>  $reason  The check that its reason still holds, for a notice a
     *                                                   sequence sends; null for one sent at once.
     */
    private static function toHolder(string $key, string $subject, string $body, array $carried = [], ?string $reason = null): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);
        $named[1][] = 'recurringItemId';

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            reason: $reason,
            typedParameters: ['name' => 'there'],
            alwaysCarried: $carried,
        );
    }
}
