<?php

declare(strict_types=1);

namespace App\Enums\Recovery;

/**
 * What comes next for an open case of a failed payment (docs/design.md PAY-26), worked out when it is read
 * and never stored (P6).
 */
enum RecoveryNextStepType: string
{
    /** The day the payer promised to pay by, on which an admin's hold of the case ends. */
    case ExpectedPayment = 'expectedPayment';

    /** The schedule's next retry of the charge. */
    case Retry = 'retry';

    /** The next message of the case's sequence. */
    case Message = 'message';

    /** The day an admin is to get in touch with the payer, until a contact is logged. */
    case Contact = 'contact';
}
