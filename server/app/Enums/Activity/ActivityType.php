<?php

declare(strict_types=1);

namespace App\Enums\Activity;

/**
 * The types of line in a person's activity (docs/design.md ADM-2, R525): each type is given by the one
 * part that keeps its records, and lines at one moment come in the order of these values. A type no
 * part gives yet has no line and is not offered.
 */
enum ActivityType: string
{
    /** A scan at a door or a machine, with its answer: let in, or turned away and why (ACC-13). */
    case Scan = 'scan';

    /** A session at a tool that a scan opened, open or ended and why, with how long it ran (ACC-9). */
    case ToolSession = 'toolSession';

    /** A message sent to the person, by its notification and channel, with how its delivery stands (MSG-8). */
    case Message = 'message';

    /** An invoice raised for the person to pay (PAY-5). */
    case Invoice = 'invoice';

    /** A payment the person made, or a refund of one (PAY-5, PAY-10). */
    case Payment = 'payment';

    /** A change of the person's membership or standing: started, changed, canceled, ended, lapsed, suspended, reinstated (MEM-6). */
    case Membership = 'membership';

    /** An agreement the person signed (AGR-3). */
    case Agreement = 'agreement';

    /** A change to the person's record, with who made it and which fields, never a value (AUD-1). */
    case Change = 'change';

    /** A certification granted to the person, renewed or revoked, with how and by whom (CERT-4, CERT-7, CERT-9). */
    case Certification = 'certification';

    /** A class or other event registered for, a registration canceled, attended at a meeting, completed, or missed as a no-show (EVT-7, EVT-21). */
    case Registration = 'registration';

    /** A violation recorded on the person, or withdrawn, with its type (VIO-7). */
    case Violation = 'violation';
}
