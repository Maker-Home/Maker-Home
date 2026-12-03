<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\SettingsReader;
use App\Support\System\SystemSettings;
use Psr\Clock\ClockInterface;

/**
 * The days memberships are counted in (docs/design.md MEM-6): the organization's, the setting
 * `organizationTimeZone` the system part declares. A membership's spans and end are whole days
 * there, and a moment's day is the day it falls on there. A reader without the setting fails rather
 * than count in another zone.
 */
final readonly class MembershipDays
{
    /** What a membership's last day is refused with when it is before today. */
    public const string ENDS_TOO_EARLY = 'A membership ends today or later.';

    /**
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  The organization's time zone.
     */
    public function __construct(
        private ClockInterface $clock,
        private SettingsReader $settings,
    ) {}

    /**
     * The moment now.
     */
    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }

    /**
     * Today, `Y-m-d`.
     */
    public function today(): string
    {
        return $this->dayOf($this->clock->now());
    }

    /**
     * Whether a membership may end on a day: today or later (docs/design.md MEM-11). The one rule, which
     * the request that assigns a membership and the service run alike.
     *
     * @param  string  $endsOn  The last day asked, `Y-m-d`.
     */
    public function mayEndOn(string $endsOn): bool
    {
        return $endsOn >= $this->today();
    }

    /**
     * The day a moment falls on, `Y-m-d`.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    public function dayOf(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone($this->zone())->format('Y-m-d');
    }

    /**
     * The moment a day is asked about at: now for today, the day's last microsecond otherwise. The last
     * moment is set on the day itself, never reached by counting from its start, since where the clock
     * change skips midnight a day starts at another hour and a day counted on from it ends on the next.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public function momentOf(string $day): \DateTimeImmutable
    {
        if ($day === $this->today()) {
            return $this->clock->now();
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $this->zone());
        if ($start === false || $start->format('Y-m-d') !== $day) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $start->setTime(23, 59, 59, 999999);
    }

    /**
     * The first moment of a day, set on the day itself: midnight, or where the clock change skips
     * midnight, the first moment the day has. Never found by counting hours from another day, since a day
     * of a clock change is 23 or 25 hours long.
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

        return $start;
    }

    /**
     * The organization's time zone.
     *
     * @throws \LogicException When the setting's value is not a zone name.
     */
    public function zone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        } catch (\Exception $exception) {
            throw new \LogicException('The organization\'s time zone is not a zone name.', 0, $exception);
        }
    }
}
