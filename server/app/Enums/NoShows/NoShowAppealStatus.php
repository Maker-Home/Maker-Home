<?php

declare(strict_types=1);

namespace App\Enums\NoShows;

/**
 * Where an appeal of a no-show stands (docs/design.md EVT-22): worked out from the appeal, its no-show and
 * the block that no-show called for, never stored apart (P6).
 */
enum NoShowAppealStatus: string
{
    /** It waits for an admin to decide it. */
    case Pending = 'pending';

    /** An admin granted it: the no-show was excused, or its block ended early, at or after the appeal. */
    case Granted = 'granted';

    /** An admin declined it, with a reason. */
    case Declined = 'declined';

    /** The no-show stopped counting otherwise, so there is nothing left to decide. */
    case Withdrawn = 'withdrawn';

    /**
     * The status of an appeal.
     *
     * @param  bool  $declined  Whether an admin declined it.
     * @param  bool  $granted  Whether its no-show was excused, or its block ended early, at or after it was made.
     * @param  bool  $counts  Whether its no-show counts now.
     */
    public static function of(bool $declined, bool $granted, bool $counts): self
    {
        return match (true) {
            $declined => self::Declined,
            $granted => self::Granted,
            ! $counts => self::Withdrawn,
            default => self::Pending,
        };
    }
}
