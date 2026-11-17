<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * A span of time something holds (docs/design.md EVT-25, section 22.2): from its start up to, but not
 * including, its end, both moments, and what holds it, by a number the caller chose. It knows nothing of
 * areas, so anything held for a time can be checked with {@see Spans}.
 */
final readonly class MeetingSpan
{
    /**
     * @param  \DateTimeImmutable  $start  The first moment held.
     * @param  \DateTimeImmutable  $end  The moment it is free again, later than the start.
     * @param  int  $holder  What holds it, by a number of the caller's own.
     *
     * @throws \InvalidArgumentException When the end is not later than the start.
     */
    public function __construct(
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public int $holder = 0,
    ) {
        if ($end <= $start) {
            throw new \InvalidArgumentException('A span ends after it starts.');
        }
    }

    /**
     * Whether it shares a moment with another span: two that only touch, one ending as the other starts,
     * share none.
     *
     * @param  self  $other  The other span.
     */
    public function overlaps(self $other): bool
    {
        return $this->start < $other->end && $other->start < $this->end;
    }
}
