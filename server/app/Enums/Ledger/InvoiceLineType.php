<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * What a line of an invoice is for (docs/design.md PAY-5, section 22.3). A line also carries its own
 * words, so a type added later needs no new table. The part that owns what a type is for says what follows
 * when a line of it is paid, and whether another system bills it.
 */
enum InvoiceLineType: string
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

    /**
     * Whether the billing schedule bills a line of this type when its term comes round (PAY-33, PAY-18):
     * a term of a membership or a service, and a recurring donation. A type billed this way is answered by
     * one source of things to bill, and `mh seams waiting` names one no source answers. Every other type
     * is raised at a purchase, by hand or by a change of plan.
     */
    public function billedOnSchedule(): bool
    {
        return match ($this) {
            self::MembershipTerm, self::ServiceTerm, self::Donation => true,
            self::ClassSeat, self::MaterialsFee, self::NoShowFee, self::Fee, self::PlanChangeCredit, self::PlanChangeCharge => false,
        };
    }
}
