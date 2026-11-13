<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * Where a membership stands on a day (docs/design.md MEM-6): always derived from its spans, its pauses,
 * its plan's grace period and the holder's suspensions, never stored (P6).
 */
enum Standing: string
{
    /** Joining was started and no paid span has begun yet. */
    case Pending = 'pending';

    /** In good standing: a paid span covers the day. */
    case Good = 'good';

    /** Past the last paid day, inside the plan's grace period. */
    case Grace = 'grace';

    /** Past the grace period. */
    case Lapsed = 'lapsed';

    /** A pause covers the day. */
    case Paused = 'paused';

    /** The holder is suspended. */
    case Suspended = 'suspended';

    /** Past its end, or canceled and past its last paid day. */
    case Ended = 'ended';

    /**
     * How good the standing is, for choosing a person's best among the memberships that cover them:
     * the higher, the better. Suspension is the person's, not a membership's, and ranks below all.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Good => 6,
            self::Grace => 5,
            self::Paused => 4,
            self::Pending => 3,
            self::Lapsed => 2,
            self::Ended => 1,
            self::Suspended => 0,
        };
    }

    /**
     * Whether the standing makes the holder a member that day (MEM-6): good and grace do.
     */
    public function isMember(): bool
    {
        return $this === self::Good || $this === self::Grace;
    }
}
