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
 *
 * That is who owes an invoice, whom it is charged to and whose balance it counts in. Whose an invoice is,
 * which every read of it, list and summary gives as its payer and the permission function reads, is
 * {@see whoseInvoice()}: one that money paid stays with whoever paid it, and any other follows who owes it.
 */
final readonly class PresentPayer
{
    /** The types of line that are for a membership, as an SQL list of their stored values. */
    private const string TYPES = "('membershipTerm', 'planChangeCredit', 'planChangeCharge')";

    /** Who pays a row of `invoices` now. */
    private const string OF_INVOICE = 'coalesce((select present_household.payer_person_id from invoice_lines present_line join memberships present_membership on present_membership.public_id = present_line.for_record join households present_household on present_household.id = present_membership.household_id where present_line.invoice_id = invoices.id and present_line.type in '.self::TYPES.' order by present_line.position limit 1), invoices.payer_person_id)';

    /** The household of the membership a row of `invoices` is for, whose present payer pays it. */
    private const string HOUSEHOLD_OF_INVOICE = '(select present_membership.household_id from invoice_lines present_line join memberships present_membership on present_membership.public_id = present_line.for_record where present_line.invoice_id = invoices.id and present_line.type in '.self::TYPES.' order by present_line.position limit 1)';

    /** Who paid a row of `invoices` last with money: the payer of its newest allocation from a payment or a credit; null where none paid it. */
    private const string LAST_MONEY_PAYER = '(select coalesce(last_payment.payer_person_id, last_credit.payer_person_id) from payment_allocations last_allocation join invoice_lines last_line on last_line.id = last_allocation.invoice_line_id left join payments last_payment on last_payment.id = last_allocation.payment_id left join credits last_credit on last_credit.id = last_allocation.credit_id where last_line.invoice_id = invoices.id and (last_allocation.payment_id is not null or last_allocation.credit_id is not null) order by last_allocation.id desc limit 1)';

    /** Who pays for what a row of `recovery_cases` is about now. */
    private const string OF_CASE = 'coalesce((select present_household.payer_person_id from memberships present_membership join households present_household on present_household.id = present_membership.household_id where present_membership.public_id = recovery_cases.for_record and recovery_cases.type in '.self::TYPES.'), recovery_cases.payer_person_id)';

    /** The household a row of `recovery_cases` is about. */
    private const string HOUSEHOLD_OF_CASE = '(select present_membership.household_id from memberships present_membership where present_membership.public_id = recovery_cases.for_record and recovery_cases.type in '.self::TYPES.')';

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
     * The SQL of the row key of the person a row of `invoices` belongs to now (MEM-2, PAY-5): an invoice
     * with nothing owed that a payment or a credit paid is the payer's of its newest allocation from a
     * payment or a credit, for good; any other, one that still owes, or one voided, waived or priced at
     * nothing that no money paid, is {@see ofInvoice()}'s. Nothing is stored: it is read from what paid
     * it and the household as it is now. What is owed, and so who is charged, stays {@see ofInvoice()}.
     *
     * @param  literal-string  $owed  The SQL of what is owed on the whole invoice, over every one of its lines.
     * @return literal-string
     */
    public static function whoseInvoice(string $owed): string
    {
        return "case when coalesce({$owed}, 0) = 0 then coalesce(".self::LAST_MONEY_PAYER.', '.self::OF_INVOICE.') else '.self::OF_INVOICE.' end';
    }

    /**
     * The SQL of the row keys of every invoice a person may owe now through a household they pay for, with
     * one placeholder for the person's row key: each invoice that holds a line for a membership of a
     * household whose payer they are now. It is read from the person's side by index, never by asking
     * every invoice who pays it, and holds more than {@see ofInvoice()} gives the person, since only an
     * invoice's first such line names its household: the caller keeps, of these and of the invoices raised
     * for the person, those {@see ofInvoice()} or {@see whoseInvoice()} gives them.
     *
     * @return literal-string
     */
    public static function householdInvoicesOf(): string
    {
        return 'select candidate_line.invoice_id from households candidate_household join memberships candidate_membership on candidate_membership.household_id = candidate_household.id join invoice_lines candidate_line on candidate_line.for_record = candidate_membership.public_id and candidate_line.type in '.self::TYPES.' where candidate_household.payer_person_id = ?';
    }

    /**
     * The SQL of the row key of the household whose present payer pays a row of `invoices`, in a query of
     * the table by its own name; null for an invoice of no household's membership.
     *
     * @return literal-string
     */
    public static function householdOfInvoice(): string
    {
        return self::HOUSEHOLD_OF_INVOICE;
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
