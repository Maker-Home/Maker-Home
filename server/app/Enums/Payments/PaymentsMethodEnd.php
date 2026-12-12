<?php

declare(strict_types=1);

namespace App\Enums\Payments;

/**
 * Why a saved payment method stopped being one (docs/design.md PAY-9, PAY-46 to PAY-48).
 */
enum PaymentsMethodEnd: string
{
    /** Another method was saved in its place, in one step (PAY-46, PAY-47). */
    case Replaced = 'replaced';

    /** Its payer removed it (PAY-9). */
    case Removed = 'removed';

    /** Its payment company handed it to another, where it has a new token (PAY-48). */
    case HandedOver = 'handedOver';

    /** A method handed over that the receiving company does not hold: it never became the saved one. */
    case NotHeld = 'notHeld';

    /**
     * A method handed over that the receiving company holds with another type, last four digits or
     * expiry than the method it was handed over from: another card, so it never became the saved one.
     */
    case NotMatched = 'notMatched';

    /** A method handed over whose pair was given again with another new token, which waits in its place. */
    case Corrected = 'corrected';

    /** Its payer was merged into a person who has a saved method of their own (MEM-14). */
    case Merged = 'merged';

    /** Its payment company reported that it removed it there, so nothing is left to remove (PAY-9). */
    case RemovedAtProvider = 'removedAtProvider';
}
