<?php

declare(strict_types=1);

namespace App\Support\Memberships;

/**
 * A plan's grace periods, each with the day it began to apply (docs/design.md MEM-3, MEM-17): standing
 * for a day reads the grace that held on that day. The grace that held on a day is the one that began
 * last on or before it; a day before every one of them reads the first, since nothing else is on file
 * for it. Two that began on the same day are told apart by the order given, the later winning.
 */
final readonly class GracePeriods
{
    /** The length of the day a grace period is counted in. */
    public const int SECONDS_A_DAY = 86400;

    /**
     * @param  list<array{from: string, days: int}>  $periods  Each grace in whole days with the day it began, `Y-m-d`, the oldest first; at least one.
     *
     * @throws \LogicException When none is given.
     */
    public function __construct(public array $periods)
    {
        if ($periods === []) {
            throw new \LogicException('A plan has a grace period.');
        }
    }

    /**
     * One grace period that has held on every day.
     *
     * @param  int  $days  The grace in whole days.
     */
    public static function always(int $days): self
    {
        return new self([['from' => '0001-01-01', 'days' => $days]]);
    }

    /**
     * A grace period in whole days, a part of a day counting as a day: a membership is in grace on each
     * day that begins before the period ends.
     *
     * @param  int  $seconds  The grace period in seconds.
     */
    public static function daysOf(int $seconds): int
    {
        return intdiv($seconds + self::SECONDS_A_DAY - 1, self::SECONDS_A_DAY);
    }

    /**
     * The grace in whole days that held on a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function on(string $day): int
    {
        $held = $this->periods[0]['days'];
        foreach ($this->periods as $period) {
            if ($period['from'] <= $day) {
                $held = $period['days'];
            }
        }

        return $held;
    }

    /**
     * The days a different grace began on, after the first: on each the standing may change.
     *
     * @return list<string>
     */
    public function changeDays(): array
    {
        return array_map(static fn (array $period): string => $period['from'], array_slice($this->periods, 1));
    }

    /**
     * Every grace in whole days that has held, each once.
     *
     * @return list<int>
     */
    public function distinctDays(): array
    {
        return array_values(array_unique(array_map(static fn (array $period): int => $period['days'], $this->periods)));
    }
}
