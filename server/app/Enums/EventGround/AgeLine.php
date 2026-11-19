<?php

declare(strict_types=1);

namespace App\Enums\EventGround;

/**
 * What a course, an event, a tool or an area allows a person of one age band (docs/design.md AGE-4): one
 * line for each band, named by the age the band starts at. A band with no line reads alone.
 */
enum AgeLine: string
{
    /** A person of the band can attend by themselves, or enter or use a tool or an area by themselves (AGE-4). */
    case Alone = 'alone';

    /** A person of the band can attend only with their guardian attending too, or enter or use a tool or an area only while their guardian is present (AGE-4, AGE-6). */
    case WithGuardian = 'withGuardian';

    /** A person of the band cannot register, and is refused at a tool or an area whatever else they hold (AGE-4). */
    case NotAtAll = 'notAtAll';

    /**
     * Whether this line shuts out more than another: not at all, then with a guardian, then alone. Where a
     * tool's or an area's line and an area's above it differ, the stricter holds (AGE-4).
     *
     * @param  self  $other  The other line.
     */
    public function isStricterThan(self $other): bool
    {
        return $this->rank() > $other->rank();
    }

    /**
     * How much the line shuts out, alone the least.
     */
    private function rank(): int
    {
        return match ($this) {
            self::Alone => 0,
            self::WithGuardian => 1,
            self::NotAtAll => 2,
        };
    }
}
