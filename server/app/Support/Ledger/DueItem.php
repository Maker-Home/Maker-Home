<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Memberships\Money;
use App\Support\Pricing\ChargedTaxRate;

/**
 * A thing to bill, before it is priced (docs/design.md PAY-5, INT-10): what type of line it becomes, what
 * it is for, its words, its amount at its list price and the term it pays for. A part that bills
 * something answers these, the price quote prices them into {@see PricedLine}s, and only a priced line is
 * ever invoiced. Who pays is the payer the invoice is raised for; a line names the person it is for only
 * where that is someone else, so a discount for an affiliation is judged by the right person.
 */
final readonly class DueItem
{
    /**
     * @param  InvoiceLineType  $type  The type of line it becomes.
     * @param  string  $forId  The public id of what it is for: the membership, the holding, the donation.
     * @param  string  $words  What the line says, for the payer.
     * @param  Money  $amount  Its amount at its list price, before any rule and before tax: below nothing for
     *                         what is given back, such as the unused part of a term when a plan changes.
     * @param  ?LineTerm  $term  The days it pays for, where it pays for days.
     * @param  ?string  $taxClassKey  The tax class its own line is in, where it is set apart from the usual
     *                                class of its type (PAY-67); null for its type's class.
     * @param  ?list<ChargedTaxRate>  $givesBackTaxes  Where it gives back part of a line already charged,
     *                                                 such as the unused days of a changed plan, the taxes
     *                                                 that line carried, by name and rate, none included:
     *                                                 its tax is given back at those rates and not at the
     *                                                 table's (PAY-69). Null for any other line.
     * @param  ?string  $givesBackClassKey  Where it gives back part of a line already charged, the key of the
     *                                      class that line was priced in, null for none: the line is filed
     *                                      in that class, as the charge was (PAY-69). Null for any other line.
     * @param  ?string  $givesBackLineId  Where it gives back part of a line already charged, that line's public
     *                                    id, given with its taxes: the line it becomes names it, and that line
     *                                    stands at that much less (PAY-42, PAY-16). Null for any other line.
     * @param  ?InvoiceLineType  $classOfType  Where it names no class of its own, the type whose class its
     *                                         line is in, where that is not its own type's: a line of an
     *                                         item paid once is in the class of `itemTerm` (PAY-67). Null
     *                                         for its own type's class.
     * @param  ?string  $freeMonthReason  Where a free month covers it, the reason the month was given, for
     *                                    the payer: the price rule of free months takes it off whole
     *                                    (PAY-73). Null for any other line.
     * @param  ?string  $personId  The public id of the person the line is for, where that is not the payer: a
     *                             seat and its materials are for the person registered, whoever pays. A
     *                             discount limited to an affiliation is judged by this person
     *                             (PAY-17, MEM-23). Null for the payer.
     * @param  bool  $discountable  Whether a discount may come off it: false for a line that is already the
     *                              difference of a discounted price, such as a change of pricing level,
     *                              so no discount comes off twice.
     *
     * @throws \InvalidArgumentException When the words are empty, or the taxes or the class of a charged line
     *                                   are given for an amount that is not below nothing, its class without
     *                                   its taxes, the line without its taxes or its taxes without the line, or
     *                                   a free month's reason is empty or on a line that is not a membership's term,
     *                                   or a term with no last day is on a line that is not a membership's term (MEM-24).
     */
    public function __construct(
        public InvoiceLineType $type,
        public string $forId,
        public string $words,
        public Money $amount,
        public ?LineTerm $term = null,
        public ?string $taxClassKey = null,
        public ?array $givesBackTaxes = null,
        public ?string $givesBackClassKey = null,
        public ?string $givesBackLineId = null,
        public ?InvoiceLineType $classOfType = null,
        public ?string $freeMonthReason = null,
        public ?string $personId = null,
        public bool $discountable = true,
    ) {
        if (trim($words) === '') {
            throw new \InvalidArgumentException('A thing to bill says what it is.');
        }
        if ($givesBackTaxes !== null && $amount->amount >= 0) {
            throw new \InvalidArgumentException('Only a line that gives back part of a charge carries the taxes of that charge.');
        }
        if ($givesBackClassKey !== null && $givesBackTaxes === null) {
            throw new \InvalidArgumentException('Only a line that gives back part of a charge, with its taxes, carries the class of that charge.');
        }
        if (($givesBackLineId === null) !== ($givesBackTaxes === null)) {
            throw new \InvalidArgumentException('A line that gives back part of a charge names that charge\'s line and carries its taxes, both or neither.');
        }
        if ($term !== null && $term->endsOn === null && $type !== InvoiceLineType::MembershipTerm) {
            throw new \InvalidArgumentException('Only a membership\'s first term may have no last day yet.');
        }
        if ($freeMonthReason !== null && (trim($freeMonthReason) === '' || $type !== InvoiceLineType::MembershipTerm || $amount->amount < 0)) {
            throw new \InvalidArgumentException('A free month covers only a membership\'s term, and says why it was given.');
        }
    }
}
