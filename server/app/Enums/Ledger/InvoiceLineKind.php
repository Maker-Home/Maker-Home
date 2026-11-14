<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * What a line of an invoice is for (docs/design.md PAY-5, section 22.3). A line also carries its own
 * words, so a kind added later needs no new table. The part that owns what a kind is for says what follows
 * when a line of it is paid, and whether another system bills it.
 */
enum InvoiceLineKind: string
{
    /** A term of a membership (MEM-3). */
    case MembershipTerm = 'membershipTerm';

    /** A term of an extra service (SVC-3). */
    case ServiceTerm = 'serviceTerm';

    /** A seat in a class. */
    case ClassSeat = 'classSeat';

    /** The materials of a class. */
    case MaterialsFee = 'materialsFee';

    /** The fee for not coming to what one registered for. */
    case NoShowFee = 'noShowFee';

    /** A donation (PAY-18). */
    case Donation = 'donation';

    /** Any other fee, raised by hand. */
    case Fee = 'fee';

    /** What is given back for the unused part of a term when a plan changes (PAY-38, PAY-43). */
    case PlanChangeCredit = 'planChangeCredit';

    /** What the new plan costs for the rest of the term when a plan changes (PAY-38, PAY-43). */
    case PlanChangeCharge = 'planChangeCharge';
}
