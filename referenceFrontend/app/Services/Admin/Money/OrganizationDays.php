<?php

declare(strict_types=1);

namespace App\Services\Admin\Money;

use App\Services\Admin\OrganizationTime;
use Psr\Clock\ClockInterface;

/**
 * Days as the billing, tax and discount code pages count them: in the organization's time zone, from the
 * clock the frontend is given, so a list that opens on the days around today opens on the organization's
 * today, and a day typed in a filter is read as a day and nothing else.
 */
final readonly class OrganizationDays
{
    /**
     * @param  ClockInterface  $clock  The time now.
     * @param  OrganizationTime  $organization  The organization's time zone.
     */
    public function __construct(
        private ClockInterface $clock,
        private OrganizationTime $organization,
    ) {}

    /**
     * Now, in the organization's time zone.
     */
    public function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone());
    }

    /**
     * Today, `Y-m-d`.
     */
    public function today(): string
    {
        return $this->now()->format('Y-m-d');
    }

    /**
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $days  How many days on; below nothing for days before.
     */
    public function fromToday(int $days): string
    {
        return $this->now()->modify(($days < 0 ? '' : '+').$days.' days')->format('Y-m-d');
    }

    /**
     * A day as a date field or a query string gives it.
     *
     * @param  ?string  $typed  What was given.
     * @return ?string The day, `Y-m-d`; null where it is empty or not a day.
     */
    public static function day(?string $typed): ?string
    {
        if ($typed === null || $typed === '') {
            return null;
        }
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $typed);

        return $read !== false && $read->format('Y-m-d') === $typed ? $typed : null;
    }
}
