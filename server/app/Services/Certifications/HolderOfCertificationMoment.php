<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRecords;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Certifications\CertificationState;
use App\Http\Resources\Certifications\CertificationRefresher;
use App\Models\Certifications\CertificationHolding;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;

/**
 * The holder a moment of a certification's period is told to (docs/design.md CERT-8, NTF-1): who the
 * hook `certification.expiring` or `certification.expired` names, with the certification's name, its
 * last day, the last day it can be renewed, and how to renew it: the refresher course and its next class
 * with a link to the class, or that none is scheduled.
 *
 * The notice is sent after the hook, so its reason is checked first, as the holding stands now: nobody is
 * told of a person no longer there, of a holding revoked or renewed since, or of one that no longer stands
 * as the hook said, due for renewal or expired.
 */
final readonly class HolderOfCertificationMoment implements NotificationReceivers
{
    /** The parameter that names the certification. */
    public const string CERTIFICATION = 'certification';

    /** The parameter that gives the period's last day. */
    public const string EXPIRES_ON = 'expiresOn';

    /** The parameter that gives the last day it can be renewed. */
    public const string RENEW_BY = 'renewBy';

    /** The parameter that says, as a sentence, how to renew it. */
    public const string REFRESHER = 'refresher';

    /** The path of a class's page on the frontend, before its id. */
    private const string CLASS_PAGE_PATH = '/events/';

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'l, F j, Y';

    /** How the start of a class is written in the notice. */
    private const string START_WORDS = 'l, F j, Y \a\t g:i A';

    /**
     * @param  PersonRecords  $people  Finds the holder.
     * @param  CertificationHoldings  $holdings  Finds the holding and where it stands.
     * @param  CertificationRefreshers  $refreshers  The refresher course and its next class.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  SettingsReader  $settings  The frontend's address and the organization's time zone.
     */
    public function __construct(
        private PersonRecords $people,
        private CertificationHoldings $holdings,
        private CertificationRefreshers $refreshers,
        private NoticeValues $values,
        private SettingsReader $settings,
    ) {}

    /**
     * The holder, where the holding still stands as the hook said.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no person, holding or grant.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? throw new \LogicException("The hook {$hook->name->value} names no person, so the notification {$entry->key} has nobody to tell.");
        $holdingId = $hook->ids['certificationHoldingId'] ?? throw new \LogicException("The hook {$hook->name->value} names no holding.");
        $grantId = $hook->ids['certificationGrantId'] ?? throw new \LogicException("The hook {$hook->name->value} names no grant.");
        $person = $this->people->find($personId);
        $holding = $this->holdings->record($holdingId);
        if ($person === null || ! $holding instanceof CertificationHolding || $holding->revoked_at !== null) {
            return [];
        }
        $last = $this->holdings->lastGrants([$holding])[$holding->id] ?? null;
        if ($last === null || $last->public_id !== $grantId) {
            return [];
        }
        $standing = $this->holdings->standingOf($holding, $holding->certification, $last, $this->holdings->today());
        $stands = $hook->name === HookName::CertificationExpired ? CertificationState::Expired : CertificationState::DueForRenewal;
        if ($standing->state !== $stands || $standing->validUntil === null || $standing->renewableUntil === null) {
            return [];
        }
        $refresher = $this->refreshers->of([$holding->certification])[$holding->certification->id] ?? null;

        return [new NotificationTarget(Recipient::person($person), [
            ...$this->values->of($person, $hook),
            self::CERTIFICATION => $holding->certification->name,
            self::EXPIRES_ON => self::day($standing->validUntil),
            self::RENEW_BY => self::day($standing->renewableUntil),
            self::REFRESHER => $this->refresherWords($refresher),
        ])];
    }

    /**
     * How to renew it, as a sentence or two.
     *
     * @param  ?CertificationRefresher  $refresher  The refresher course and its next class; null for none.
     */
    private function refresherWords(?CertificationRefresher $refresher): string
    {
        if ($refresher === null) {
            return 'Ask an admin how to renew it.';
        }
        $course = "To renew it, take the refresher course {$refresher->course->name}.";
        $class = $refresher->nextClass;
        if ($class === null) {
            return "{$course} No class of that course is scheduled yet.";
        }
        if ($class->startsAt === null) {
            return "{$course} Its next class is {$class->title}.";
        }
        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);
        $starts = CarbonImmutable::instance($class->startsAt)->setTimezone(in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC')->format(self::START_WORDS);
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');

        return "{$course} Its next class starts {$starts}".($frontend === '' ? '.' : ': '.$frontend.self::CLASS_PAGE_PATH.$class->id->value);
    }

    /**
     * A day in words.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    private static function day(string $day): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($date === false) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $date->format(self::DAY_WORDS);
    }
}
