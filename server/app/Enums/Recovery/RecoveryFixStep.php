<?php

declare(strict_types=1);

namespace App\Enums\Recovery;

/**
 * The step that led to a failed payment being paid (docs/design.md PAY-31, REP-4): the last thing done
 * before the payment, worked out each time from the case's charges, messages and notes, and never stored
 * (P6). The first that holds, in this order, is the case's.
 */
enum RecoveryFixStep: string
{
    /** The charge that paid was a retry the schedule made on one of its days. */
    case Retry = 'retry';

    /** An admin logged a personal contact with the payer after the last message and before the payment. */
    case Contact = 'contact';

    /** A message about the case went to the payer before the payment. */
    case Message = 'message';

    /** It was paid with nothing sent before it. */
    case None = 'none';

    /**
     * Its name, for a person.
     */
    public function words(): string
    {
        return match ($this) {
            self::Retry => 'Retry',
            self::Contact => 'Contact',
            self::Message => 'Message',
            self::None => 'None',
        };
    }
}
