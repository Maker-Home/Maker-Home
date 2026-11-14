<?php

declare(strict_types=1);

namespace App\Support\Imports;

/**
 * What a run read of a source's money, for the comparison (docs/design.md MIG-3): the source's ids of the
 * invoices and the payments it read, and the totals the source's own records come to, as the source
 * writes them, in minor units of the organization's currency. A record that could not be read as an
 * invoice or a payment is counted and adds nothing to a total.
 */
final class ImportedMoneyFigures
{
    /** @var list<string> The source's ids of the invoices read. */
    public array $invoices = [];

    /** @var list<string> The source's ids of the payments read. */
    public array $payments = [];

    /** What the invoices read come to, with their taxes. */
    public int $invoiced = 0;

    /** What is still owed of them, as the source says. */
    public int $owed = 0;

    /** What the payments read come to. */
    public int $paid = 0;

    /**
     * @param  bool  $readsInvoices  Whether the source reads invoices.
     * @param  bool  $readsPayments  Whether the source reads payments.
     */
    public function __construct(
        public readonly bool $readsInvoices,
        public readonly bool $readsPayments,
    ) {}
}
