<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\SettingsReader;
use App\Services\Memberships\MembershipDays;
use App\Support\System\SystemSettings;

/**
 * The organization's calendar, as sessions are placed on it (docs/design.md EVT-2, EVT-15, OPS-9; decision 3
 * of the plan): a session's start and end are moments in UTC, and the day a moment falls on is the
 * organization's, from {@see MembershipDays}. A span of days begins at the first moment of its first day
 * there, and a repeat keeps the time of day there across a change of the clocks.
 */
final readonly class SessionDays
{
    /**
     * @param  SettingsReader  $settings  The organization's time zone.
     * @param  MembershipDays  $days  The day a moment falls on.
     */
    public function __construct(
        private SettingsReader $settings,
        private MembershipDays $days,
    ) {}

    /**
     * The moment now.
     */
    public function now(): \DateTimeImmutable
    {
        return $this->days->now();
    }

    /**
     * The day a moment falls on where the organization is, `Y-m-d`.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    public function dayOf(\DateTimeInterface $moment): string
    {
        return $this->days->dayOf($moment);
    }

    /**
     * The first moment of a day where the organization is, in UTC. Where the change of the clocks skips
     * midnight, the day begins at the first moment that exists.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public function startOf(string $day): \DateTimeImmutable
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $this->zone());
        if ($start === false || $start->format('Y-m-d') !== $day) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $start->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * The day after a day, `Y-m-d`.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on.
     */
    public static function daysAfter(string $day, int $days): string
    {
        return (new \DateTimeImmutable($day.' 12:00', new \DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }

    /**
     * A moment moved by whole days on the organization's calendar, at the same time of day there, in UTC. A
     * time of day the clocks skip on the day it lands is the first moment after it that exists.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     * @param  int  $days  How many days on.
     */
    public function movedByDays(\DateTimeInterface $moment, int $days): \DateTimeImmutable
    {
        $local = \DateTimeImmutable::createFromInterface($moment)->setTimezone($this->zone());
        [$year, $month, $day] = array_map('intval', explode('-', self::daysAfter($local->format('Y-m-d'), $days)));
        $moved = $local->setDate($year, $month, $day)->setTime((int) $local->format('H'), (int) $local->format('i'), (int) $local->format('s'), (int) $local->format('u'));

        return $moved->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * A moment as the organization's clock shows it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    public function local(\DateTimeInterface $moment): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone($this->zone());
    }

    /**
     * The organization's time zone.
     *
     * @throws \LogicException When the setting's value is not a zone name.
     */
    private function zone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        } catch (\Exception $exception) {
            throw new \LogicException('The organization\'s time zone is not a zone name.', 0, $exception);
        }
    }
}
