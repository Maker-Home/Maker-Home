<?php

declare(strict_types=1);

namespace App\Support\People;

/**
 * One age band (docs/design.md AGE-2, PRM-9): the ages from `from` up to, but not including, `until`.
 * The last band has no upper end. A band is named by the age it starts at, since the lines are
 * settings and a name would go stale when one moves.
 */
final readonly class AgeBand
{
    /**
     * @param  int  $from  The first age in the band, in whole years.
     * @param  ?int  $until  The first age past the band; null for the last band.
     *
     * @throws \InvalidArgumentException When the band is empty or starts below zero.
     */
    public function __construct(
        public int $from,
        public ?int $until,
    ) {
        if ($from < 0 || ($until !== null && $until <= $from)) {
            throw new \InvalidArgumentException('An age band starts at zero or more and ends after it starts.');
        }
    }

    /**
     * Whether an age is in the band.
     *
     * @param  int  $age  An age in whole years.
     */
    public function contains(int $age): bool
    {
        return $age >= $this->from && ($this->until === null || $age < $this->until);
    }
}
