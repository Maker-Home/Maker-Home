<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Services\Ledger\LedgerPeriods;

/**
 * What was owed of one line at the end of a day (docs/design.md REP-2, PAY-5), as {@see LedgerPeriods}
 * reads it: who pays its invoice now, the invoice's due day and what was owed.
 */
final readonly class OwedLine
{
    /**
     * @param  int  $payerKey  The row key of who pays its invoice now ({@see PresentPayer}).
     * @param  int  $invoiceKey  The row key of its invoice.
     * @param  string  $currency  The invoice's currency.
     * @param  string  $dueOn  The invoice's due day, `Y-m-d`.
     * @param  int  $owed  What was owed of it, in minor units, above nothing.
     */
    public function __construct(
        public int $payerKey,
        public int $invoiceKey,
        public string $currency,
        public string $dueOn,
        public int $owed,
    ) {}
}
