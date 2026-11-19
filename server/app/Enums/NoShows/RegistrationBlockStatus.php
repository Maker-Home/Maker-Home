<?php

declare(strict_types=1);

namespace App\Enums\NoShows;

/**
 * Where a block from registering stands as the API gives it (docs/design.md EVT-21): waiting, how it was
 * decided, and for one approved whether it holds now or is over. Worked out from the block's state and its
 * end, never stored apart.
 */
enum RegistrationBlockStatus: string
{
    /** It waits for an admin to approve or decline it. */
    case Pending = 'pending';

    /** An admin declined it, with a reason. */
    case Declined = 'declined';

    /** The system withdrew it while it waited, since the no-show that called for it no longer does. */
    case Withdrawn = 'withdrawn';

    /** An admin approved it, and it holds now. */
    case Active = 'active';

    /** An admin approved it, and it is over: it ran out, or an admin ended it early. */
    case Ended = 'ended';

    /**
     * The status of a block at a moment.
     *
     * @param  RegistrationBlockState  $state  Its state.
     * @param  ?\DateTimeInterface  $endsAt  When it ends, for one approved; the moment itself counts as over.
     * @param  \DateTimeInterface  $at  The moment.
     */
    public static function of(RegistrationBlockState $state, ?\DateTimeInterface $endsAt, \DateTimeInterface $at): self
    {
        return match ($state) {
            RegistrationBlockState::Pending => self::Pending,
            RegistrationBlockState::Declined => self::Declined,
            RegistrationBlockState::Withdrawn => self::Withdrawn,
            RegistrationBlockState::Approved => $endsAt !== null && $endsAt > $at ? self::Active : self::Ended,
        };
    }
}
