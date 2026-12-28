<?php

declare(strict_types=1);

namespace App\Support\Imports;

/**
 * What a run read of a source's money and what is here of it, for the comparison (MIG-3):
 * the source's ids of the invoices and the payments it read, and the totals the source's own records come
 * to, as the source writes them, in minor units of the organization's currency, a record refused here
 * included where its amount can be read; how many records no amount could be read of; what of them is
 * brought here and what that comes to, a voided payment left out; and, for a whole read, how many brought
 * here that the source voided or stopped giving the run did not void, the conflicts. An invoice the source
 * voided is read and counted apart: it adds to no total. From a source that gives outlines, the source's figures are its outlines', and the documents that wait for a full read are
 * counted as still to bring. A donation's payment is counted apart, since it is not brought yet; what the
 * source says was refunded of its payments is counted against the refunds an import brought of them.
 */
final class ImportedMoneyFigures
{
    /** @var list<string> The source's ids of the invoices read that the source has not voided. */
    public array $invoices = [];

    /** @var list<string> The source's ids of the invoices read that the source voided. */
    public array $voidedInvoices = [];

    /** @var list<string> The source's ids of the payments read. */
    public array $payments = [];

    /** What the invoices read come to, with their taxes. */
    public int $invoiced = 0;

    /** What is still owed of them, as the source says. */
    public int $owed = 0;

    /** What the payments read come to. */
    public int $paid = 0;

    /** How many invoices read no amount could be read of, so the source's totals leave them out. */
    public int $invoicesLeftOut = 0;

    /** How many payments read no amount could be read of, so the source's totals leave them out. */
    public int $paymentsLeftOut = 0;

    /** How many of the invoices read are brought here. */
    public int $invoicesHere = 0;

    /** What those come to here, with their taxes. */
    public int $invoicedHere = 0;

    /** What is owed of them here. */
    public int $owedHere = 0;

    /** How many of the payments read are brought here. */
    public int $paymentsHere = 0;

    /** What those come to here. */
    public int $paidHere = 0;

    /** How many invoices brought here the source has voided since that the run did not void. */
    public int $voidedHere = 0;

    /** How many invoices brought here that are gone from the source the run did not void; counted only for a whole read. */
    public int $invoicesGone = 0;

    /** How many payments brought here that are gone from the source the run did not void; counted only for a whole read of payments. */
    public int $paymentsGone = 0;

    /** How many invoices of payers placed here wait for a full read by a later run. */
    public int $invoicesToBring = 0;

    /** How many payments of payers placed here wait for a full read by a later run. */
    public int $paymentsToBring = 0;

    /** How many payments read are a donation's, which the import does not bring. */
    public int $donations = 0;

    /** How many payments read the source says it refunded in part or whole. */
    public int $refunded = 0;

    /** What the source says it refunded of them, in minor units. */
    public int $refundedTotal = 0;

    /** How many payments brought here from the source's payments read carry a refund an import brought. */
    public int $refundedHere = 0;

    /** What the refunds an import brought of those payments gave back, in minor units. */
    public int $refundedTotalHere = 0;

    /**
     * @param  bool  $readsInvoices  Whether the source reads invoices.
     * @param  bool  $readsPayments  Whether the source reads payments.
     * @param  bool  $paymentsWhole  Whether every payment was read, not only those changed since a moment.
     * @param  bool  $fromOutlines  Whether the source's figures are its outlines', from a source that gives them.
     */
    public function __construct(
        public readonly bool $readsInvoices,
        public readonly bool $readsPayments,
        public readonly bool $paymentsWhole = true,
        public readonly bool $fromOutlines = false,
    ) {}
}
