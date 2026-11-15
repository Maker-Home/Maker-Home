<?php

declare(strict_types=1);

namespace App\Support\Ledger;

/**
 * Who pays a household's invoice and its case of a failed payment now (docs/design.md MEM-2, R207, R245,
 * R292, D218): the one rule, as the SQL every read of it uses. A household's membership is answered as
 * its present payer's, and so is what is billed for it: an invoice that holds a line for a membership that
 * covers a household, its dues or a change of its plan, is the household's present payer's to pay, and so
 * is a case opened for such a membership. Nothing is rewritten: the payer written on the invoice and on
 * the case stays as it was raised, and who pays it is read from the household's payer on the day asked.
 * Any other invoice or case, a class a payer registered for among them, is the payer's it was raised for.
 */
final readonly class PresentPayer
{
    /** The kinds of line that are for a membership, as an SQL list of their stored values. */
    private const string KINDS = "('membershipTerm', 'planChangeCredit', 'planChangeCharge')";

    /** Who pays a row of `invoices` now. */
    private const string OF_INVOICE = 'coalesce((select present_household.payer_person_id from invoice_lines present_line join memberships present_membership on present_membership.public_id = present_line.for_record join households present_household on present_household.id = present_membership.household_id where present_line.invoice_id = invoices.id and present_line.kind in '.self::KINDS.' order by present_line.position limit 1), invoices.payer_person_id)';

    /** Who pays for what a row of `recovery_cases` is about now. */
    private const string OF_CASE = 'coalesce((select present_household.payer_person_id from memberships present_membership join households present_household on present_household.id = present_membership.household_id where present_membership.public_id = recovery_cases.for_record and recovery_cases.kind in '.self::KINDS.'), recovery_cases.payer_person_id)';

    /** The household a row of `recovery_cases` is about. */
    private const string HOUSEHOLD_OF_CASE = '(select present_membership.household_id from memberships present_membership where present_membership.public_id = recovery_cases.for_record and recovery_cases.kind in '.self::KINDS.')';

    /**
     * The SQL of the row key of who pays an invoice now, in a query of the table `invoices` by its own
     * name: its household's present payer where one of its lines is for a membership that covers a
     * household, its own payer otherwise.
     *
     * @return literal-string
     */
    public static function ofInvoice(): string
    {
        return self::OF_INVOICE;
    }

    /**
     * The SQL of the row key of who pays for what a case of a failed payment is about now, in a query of
     * the table `recovery_cases` by its own name: its household's present payer where it is about a
     * membership that covers a household, its own payer otherwise.
     *
     * @return literal-string
     */
    public static function ofCase(): string
    {
        return self::OF_CASE;
    }

    /**
     * The SQL of the row key of the household a case of a failed payment is about, in a query of the
     * table `recovery_cases` by its own name; null where it is about no household's membership.
     *
     * @return literal-string
     */
    public static function householdOfCase(): string
    {
        return self::HOUSEHOLD_OF_CASE;
    }
}
