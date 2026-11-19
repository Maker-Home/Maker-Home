<?php

declare(strict_types=1);

namespace App\Support\NoShows;

use App\Models\Registrations\Registration;

/**
 * One no-show of a person on the ladder (docs/design.md EVT-21), worked out and never stored (P6): the
 * registration, when its class ended, whether it counts and its step.
 */
final readonly class NoShow
{
    /**
     * @param  Registration  $registration  The registration that is a no-show.
     * @param  \DateTimeImmutable  $classEndedAt  When its class ended: when its last meeting ended.
     * @param  bool  $counts  Whether it counts: it is not excused, and its event has a seat limit or the
     *                        setting counts one without.
     * @param  ?int  $step  Its step, 1 or more: one more than the person's other counted no-shows whose class
     *                      ended in the window before its own did; null where it does not count.
     */
    public function __construct(
        public Registration $registration,
        public \DateTimeImmutable $classEndedAt,
        public bool $counts,
        public ?int $step,
    ) {}

    /**
     * Whether it calls for a block: it counts, at the second step or later.
     */
    public function callsForBlock(): bool
    {
        return $this->step !== null && $this->step >= 2;
    }
}
