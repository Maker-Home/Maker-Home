<?php

declare(strict_types=1);

namespace App\Support\Imports;

/**
 * What a run read of a source's money and what is here of it, for the comparison (docs/design.md MIG-3):
 * the source's ids of the invoices and the payments it read, and the totals the source's own records come
 * to, as the source writes them, in minor units of the organization's currency, a record refused here
 * included where its amount can be read; how many records no amount could be read of; what of them is
 * brought here and what that comes to; and, for a whole read, how many brought here the source no longer
 * gives. An invoice the source voided is read and counted apart: it adds to no total.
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

    /** How many invoices brought here the source has voided since. */
    public int $voidedHere = 0;

    /** How many invoices brought here the source no longer gives; counted only for a whole read. */
    public int $invoicesGone = 0;

    /** How many payments brought here the source no longer gives; counted only for a whole read of payments. */
    public int $paymentsGone = 0;

    /**
     * @param  bool  $readsInvoices  Whether the source reads invoices.
     * @param  bool  $readsPayments  Whether the source reads payments.
     * @param  bool  $paymentsWhole  Whether every payment was read, not only those changed since a moment.
     */
    public function __construct(
        public readonly bool $readsInvoices,
        public readonly bool $readsPayments,
        public readonly bool $paymentsWhole = true,
    ) {}
}
