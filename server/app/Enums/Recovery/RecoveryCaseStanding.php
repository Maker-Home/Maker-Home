<?php

declare(strict_types=1);

namespace App\Enums\Recovery;

/**
 * Where a case of a failed payment stands (docs/design.md PAY-22, PAY-26), worked out from its lines, the
 * charges that pay them, a hold and a closing whenever it is asked, and never stored (P6). The first three
 * are open: the case is followed up. The last two are not.
 */
enum RecoveryCaseStanding: string
{
    /** A retry of the charge is still to come, or is under way. */
    case Retrying = 'retrying';

    /** Nothing more is tried by itself: the member is asked to pay, or to save a method that works. */
    case WaitingOnMember = 'waitingOnMember';

    /** The admins follow it up: its day for a personal contact came, or an admin holds it. */
    case WithAdmins = 'withAdmins';

    /** Every line of it is paid, or owes nothing. */
    case Recovered = 'recovered';

    /** An admin closed it, or what it was for ended, with something still owed. */
    case Ended = 'ended';

    /**
     * Whether a case that stands so is still followed up.
     */
    public function isOpen(): bool
    {
        return $this !== self::Recovered && $this !== self::Ended;
    }
}
