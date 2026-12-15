<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Programs\ProgramStudents;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Memberships\FirstTerms;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The invoice for the first term of a membership an admin assigned to be paid (docs/design.md MEM-11,
 * PAY-13, D309, MEM-24): one `membershipTerm` line for a whole term of the plan from its first day, or, where
 * the plan names a program its first term starts after and the holder has not completed it, from its first day
 * with no last day, the limit on the start counting from that day; at the plan's
 * price as the price quote prices it, due that day and raised to whoever pays for the membership. The
 * payer's credit is spent on it, and no charge is ordered, so the payer is told of what is left to pay
 * (PAY-13). It is an ordinary invoice: paid in the portal, by an outside payment an admin records or by a
 * charge an admin orders, its line's handler records the span and begins the billing day
 * ({@see MembershipTermPaid}); a term that can no longer be paid is voided by the nightly void
 * ({@see EndedTermVoids}). Raised again for the same membership, the first invoice is answered.
 */
final readonly class FirstTermInvoices
{
    /** What an invoice of a first term is raised for, before the membership's public id. */
    public const string ORIGIN_KEY_PREFIX = 'firstTerm:';

    /**
     * @param  PriceQuotes  $quotes  Prices the term.
     * @param  Ledger  $ledger  Raises the invoice and spends the payer's credit on it.
     * @param  LoggerInterface  $log  The log.
     * @param  FirstTerms  $terms  The first term the plan bills.
     * @param  ProgramStudents  $students  Whether the holder has completed the plan's program.
     */
    public function __construct(
        private PriceQuotes $quotes,
        private Ledger $ledger,
        private LoggerInterface $log,
        private FirstTerms $terms,
        private ProgramStudents $students,
    ) {}

    /**
     * Raise the invoice of a membership's first term, inside the caller's transaction.
     *
     * @param  Membership  $membership  The membership, opened with no paid span.
     * @param  Plan  $plan  Its plan.
     * @param  Person  $payer  Who pays for it.
     * @param  string  $firstDay  The term's first day, `Y-m-d`, which is the day it is due.
     * @return Invoice|Refusal A refusal with code `priceUnavailable` where the term cannot be priced now,
     *                         `currencyRefused` for a plan in another currency than the organization's, or
     *                         `notFound` for a payer merged into another person.
     */
    public function raise(Membership $membership, Plan $plan, Person $payer, string $firstDay): Invoice|Refusal
    {
        $waits = $plan->first_term_program_id !== null && ! ($this->students->listCompleted($plan->first_term_program_id, [$membership->person_id])[$membership->person_id] ?? false);
        $term = $this->terms->firstTerm($plan, $firstDay, $waits);
        $item = new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, $this->terms->words($plan, $term), $plan->price(), $term);
        $priced = $this->quotes->quote(new PriceRequest([$item], $firstDay, $payer->public_id));
        if ($priced instanceof Refusal) {
            // No code is given here, so a refusal of one is the price that cannot be worked out.
            return $priced->code === RefusalCode::CodeRefused
                ? new Refusal(RefusalCode::PriceUnavailable, 'The price cannot be worked out now, so the membership is not assigned.', 'The price quote refused the first term.')
                : $priced;
        }
        $invoice = $this->ledger->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, $priced, $firstDay, originKey: self::ORIGIN_KEY_PREFIX.$membership->public_id));
        if ($invoice instanceof Refusal) {
            return $invoice;
        }
        $spent = $this->ledger->spendCredit($invoice);
        if ($spent instanceof Refusal) {
            return $spent;
        }
        $this->log->info('A first membership term was invoiced', ['membershipId' => $membership->public_id, 'invoiceId' => $invoice->public_id, 'creditSpent' => $spent]);

        return $invoice;
    }
}
