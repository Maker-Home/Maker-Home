<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;

/**
 * A line of an invoice as read (docs/design.md PAY-5, PAY-42, PAY-68): the line, its price changes and
 * taxes in their order, its adjustments, and what it comes to now.
 */
final readonly class LineView
{
    /**
     * @param  InvoiceLine  $line  The line.
     * @param  list<InvoiceLinePriceChange>  $priceChanges  Its price changes, in the order the rules ran.
     * @param  list<InvoiceLineTax>  $taxes  Its taxes, in order.
     * @param  list<InvoiceAdjustment>  $adjustments  Its voids and amounts waived, the oldest first.
     * @param  LineFigures  $figures  What it comes to now.
     */
    public function __construct(
        public InvoiceLine $line,
        public array $priceChanges,
        public array $taxes,
        public array $adjustments,
        public LineFigures $figures,
    ) {}
}
