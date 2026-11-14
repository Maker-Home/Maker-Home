<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Models\IntegrationKeys\IntegrationKey;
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
 * them, so a day whose clocks go forward at midnight starts when that zone says it does. What was made is read from the keys; what was replaced, from the audit trail, which
 * records each new secret by the field's name and never its value. A key's name is what an admin typed,
 * so an address nobody confirmed is sent a neutral word in its place (R80).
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
    private const string NAMES_NOT_SHOWN = 'the keys listed on the integration keys page';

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
        $body = 'Hello {name}. On {day} these integration keys of {organization} were made: {made}. These were given a new secret: {replaced}.';

        return new NotificationEntry(
            key: self::NOTIFICATION_KEY,
            hook: null,
            receivers: null,
            audience: Audience::Role,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::DailySummary,
            defaults: [new Wording(Channel::Email, 'Integration keys made and replaced', $body), new Wording(Channel::ChatDirectMessage, null, $body)],
            samples: ['name' => 'Sample Person', 'organization' => 'Organization name', 'day' => 'the day before', 'made' => 'Sample door reader', 'replaced' => self::NONE],
            typedParameters: ['name' => 'there', 'made' => self::NAMES_NOT_SHOWN, 'replaced' => self::NAMES_NOT_SHOWN],
            handedAgainOnSchedule: true,
        );
    }

    /**
     * Send the summary of each of the organization's last whole days that has keys to every system admin,
     * oldest first, once it is the hour; a day an admin was handed before is not handed again.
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
        for ($back = self::DAYS_CAUGHT_UP; $back >= 1; $back--) {
            $from = $now->subDays($back)->startOfDay();
            $handed += $this->sendDay($from, $now->subDays($back - 1)->startOfDay());
        }

        return $handed;
    }

    /**
     * Send the summary of one day to every system admin, when it has keys.
     *
     * @param  CarbonImmutable  $from  The day's start, in the organization's zone.
     * @param  CarbonImmutable  $to  The next day's start.
     * @return int How many admins were handed it.
     */
    private function sendDay(CarbonImmutable $from, CarbonImmutable $to): int
    {
        [$made, $replaced] = $this->madeAndReplaced($from, $to);
        if ($made === [] && $replaced === []) {
            return 0;
        }
        $parameters = [
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'day' => $from->format('Y-m-d'),
            'made' => $made === [] ? self::NONE : implode(', ', $made),
            'replaced' => $replaced === [] ? self::NONE : implode(', ', $replaced),
        ];
        $handed = 0;
        foreach ($this->roles->systemAdmins() as $admin) {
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
     * The names of the keys made, and of those given a new secret, in a span, each in the order it happened.
     *
     * @param  CarbonImmutable  $from  From this moment.
     * @param  CarbonImmutable  $to  To before this one.
     * @return array{0: list<string>, 1: list<string>}
     */
    public function madeAndReplaced(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $made = IntegrationKey::query()->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc())->orderBy('id')->pluck('name')->all();
        $replacedIds = $this->audit->changedBetween((new IntegrationKey)->auditRecordKind(), 'secretHash', $from, $to);
        $names = $replacedIds === [] ? [] : IntegrationKey::query()->whereIn('public_id', $replacedIds)->pluck('name', 'public_id')->all();
        $replaced = [];
        foreach ($replacedIds as $id) {
            if (isset($names[$id])) {
                $replaced[] = (string) $names[$id];
            }
        }

        return [array_values(array_map('strval', $made)), $replaced];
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
