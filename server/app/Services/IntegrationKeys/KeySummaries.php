<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Services\Notifications\NotificationRoles;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The daily summary of the integration keys made and replaced (docs/design.md SEC-28, R72, section 6.3):
 * each system admin is told once a day, by name, which keys were made and which were given a new secret
 * on the organization's day before, so a key nobody meant to make or replace is seen by someone other
 * than the person who did it. A day with none sends nothing.
 *
 * It goes at a decent hour of the organization's day ({@see SENT_FROM_HOUR}): the scheduler runs it every
 * hour, a run before that hour does nothing, and the origin of each summary is the day it is about, so
 * a later run sends nothing more and an admin a run could not reach now is handed it again by the next.
 * Each run covers the last {@see DAYS_CAUGHT_UP} whole days, oldest first, so a day whose summary was not
 * handed over by its end, the scheduler being down or the transport not taking it, is still told. A day
 * runs from the start of one date of the organization's zone to the start of the next, as the zone has
 * them, so a day whose clocks go forward at midnight starts when that zone says it does. What was made is
 * read from the keys; what was replaced, from the audit trail, which records each new secret by the
 * field's name and never its value.
 *
 * A key is named by its short id, which nobody typed and which never changes (API-22), and each count is
 * a number of its own, so no name a key's maker chose, or changed since, can make a list read as none or
 * as another key. A key's name is what an admin typed, so the names are a parameter apart, which an
 * address nobody confirmed is sent a neutral word in place of (R80). A day is handed only to a system
 * admin whose holding of the role began before the day ended, so a person made one is not handed the
 * days before.
 */
final readonly class KeySummaries
{
    /** The key of the summary in the catalogue of notifications. */
    public const string NOTIFICATION_KEY = 'integrationKeys.dailySummary';

    /** The hour of the organization's day from which the summary of the day before is sent. */
    public const int SENT_FROM_HOUR = 9;

    /** How many whole days before today each run covers. */
    public const int DAYS_CAUGHT_UP = 7;

    /** What a list says when it names no key. */
    public const string NONE = 'none';

    /** The neutral text of a list of names, for an address nobody confirmed. */
    private const string NAMES_NOT_SHOWN = 'shown on the integration keys page';

    /**
     * @param  AuditReader  $audit  Which keys were given a new secret.
     * @param  NotificationRoles  $roles  Who the system admins are.
     * @param  Notifier  $notifier  Sends each summary.
     * @param  SettingsReader  $settings  The organization's name and time zone.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Says a summary waits.
     */
    public function __construct(
        private AuditReader $audit,
        private NotificationRoles $roles,
        private Notifier $notifier,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The summary as the catalogue of notifications holds it: to the system admins, by this part, caused
     * by no hook.
     */
    public static function notification(): NotificationEntry
    {
        $body = 'Hello {name}. On {day}, {madeCount} integration keys of {organization} were made, by short id: {made}. Their names: {madeNames}. {replacedCount} were given a new secret, by short id: {replaced}. Their names: {replacedNames}.';

        return new NotificationEntry(
            key: self::NOTIFICATION_KEY,
            hook: null,
            receivers: null,
            audience: Audience::Role,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::DailySummary,
            defaults: [Wording::long('Integration keys made and replaced', $body), Wording::short($body)],
            samples: ['name' => 'Sample Person', 'organization' => 'Organization name', 'day' => 'the day before', 'madeCount' => '1', 'made' => 'k3yShortId01', 'madeNames' => 'Sample door reader', 'replacedCount' => '0', 'replaced' => self::NONE, 'replacedNames' => self::NONE],
            typedParameters: ['name' => 'there', 'madeNames' => self::NAMES_NOT_SHOWN, 'replacedNames' => self::NAMES_NOT_SHOWN],
            handedAgainOnSchedule: true,
        );
    }

    /**
     * Send the summary of each of the organization's last whole days that has keys to every system admin
     * who held the role before the day ended, oldest first, once it is the hour; a day an admin was handed
     * before is not handed again.
     *
     * @return int How many summaries were handed to admins in this run, or found handed before; 0 before
     *             the hour and when no day has any.
     */
    public function send(): int
    {
        $zone = $this->zone();
        $now = CarbonImmutable::instance($this->clock->now())->setTimezone($zone);
        if ($now->hour < self::SENT_FROM_HOUR) {
            return 0;
        }
        $handed = 0;
        $admins = $this->roles->systemAdminsWithStart();
        for ($back = self::DAYS_CAUGHT_UP; $back >= 1; $back--) {
            $from = $now->subDays($back)->startOfDay();
            $handed += $this->sendDay($from, $now->subDays($back - 1)->startOfDay(), $admins);
        }

        return $handed;
    }

    /**
     * Send the summary of one day to every system admin who held the role before it ended, when it has
     * keys.
     *
     * @param  CarbonImmutable  $from  The day's start, in the organization's zone.
     * @param  CarbonImmutable  $to  The next day's start.
     * @param  list<array{person: Person, since: CarbonImmutable}>  $admins  The system admins, each with when their holding began.
     * @return int How many admins were handed it.
     */
    private function sendDay(CarbonImmutable $from, CarbonImmutable $to, array $admins): int
    {
        [$made, $replaced] = $this->madeAndReplaced($from, $to);
        if ($made === [] && $replaced === []) {
            return 0;
        }
        $parameters = [
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'day' => $from->format('Y-m-d'),
            'madeCount' => (string) count($made),
            'made' => self::listed(array_column($made, 'shortId')),
            'madeNames' => self::listed(array_column($made, 'name')),
            'replacedCount' => (string) count($replaced),
            'replaced' => self::listed(array_column($replaced, 'shortId')),
            'replacedNames' => self::listed(array_column($replaced, 'name')),
        ];
        $handed = 0;
        foreach ($admins as ['person' => $admin, 'since' => $since]) {
            if (! $since->lessThan($to)) {
                continue;
            }
            try {
                $this->notifier->send(self::NOTIFICATION_KEY, new NotificationTarget(Recipient::person($admin), ['name' => $admin->name, ...$parameters]), 'integrationKeysSummary.'.$from->format('Y-m-d'));
                $handed++;
            } catch (MessageNotYetSent) {
                $this->log->warning('An admin could not be handed the summary of keys now; it waits for the next run', ['notificationKey' => self::NOTIFICATION_KEY, 'personId' => $admin->public_id]);
            }
        }

        return $handed;
    }

    /**
     * The keys made, and those given a new secret, in a span, each by its short id and its name as it is
     * now, in the order it happened.
     *
     * @param  CarbonImmutable  $from  From this moment.
     * @param  CarbonImmutable  $to  To before this one.
     * @return array{0: list<array{shortId: string, name: string}>, 1: list<array{shortId: string, name: string}>}
     */
    public function madeAndReplaced(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $made = [];
        foreach (IntegrationKey::query()->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc())->orderBy('id')->get() as $key) {
            $made[] = ['shortId' => $key->short_code, 'name' => $key->name];
        }
        $replacedIds = $this->audit->changedBetween((new IntegrationKey)->auditRecordType(), 'secretHash', $from, $to);
        $keys = $replacedIds === [] ? [] : IntegrationKey::query()->whereIn('public_id', $replacedIds)->get()->keyBy('public_id')->all();
        $replaced = [];
        foreach ($replacedIds as $id) {
            if (isset($keys[$id])) {
                $replaced[] = ['shortId' => $keys[$id]->short_code, 'name' => $keys[$id]->name];
            }
        }

        return [$made, $replaced];
    }

    /**
     * A list as the summary says it: its items in order, or that it has none.
     *
     * @param  list<string>  $items  The items.
     */
    private static function listed(array $items): string
    {
        return $items === [] ? self::NONE : implode(', ', $items);
    }

    /**
     * The organization's time zone, which decides where its day ends.
     */
    private function zone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }
}
