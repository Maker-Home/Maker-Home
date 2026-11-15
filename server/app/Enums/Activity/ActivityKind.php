<?php

declare(strict_types=1);

namespace App\Enums\Activity;

/**
 * The kinds of line in a person's activity (docs/design.md ADM-2, R525): each kind is given by the one
 * part that keeps its records, and lines at one moment come in the order of these values. A kind no
 * part gives yet has no line and is not offered. A later part adds its kind when it lands: a class
 * registered for, attended or missed, a certification, a session on a device.
 */
enum ActivityKind: string
{
    /** A scan at a door or a machine, with its answer: let in, or turned away and why (ACC-13). */
    case Scan = 'scan';

    /** A message sent to the person, by its notification and channel, with how its delivery stands (MSG-8). */
    case Message = 'message';

    /** An invoice raised for the person to pay (PAY-5). */
    case Invoice = 'invoice';

    /** A payment the person made, or a refund of one (PAY-5, PAY-10). */
    case Payment = 'payment';

    /** A change of the person's membership or standing: started, changed, paused, resumed, canceled, ended, lapsed, suspended, reinstated (MEM-6). */
    case Membership = 'membership';

    /** An agreement the person signed (AGR-3). */
    case Agreement = 'agreement';

    /** A change to the person's record, with who made it and which fields, never a value (AUD-1). */
    case Change = 'change';
}
