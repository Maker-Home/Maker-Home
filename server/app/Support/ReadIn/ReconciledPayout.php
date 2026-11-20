<?php

declare(strict_types=1);

namespace App\Support\ReadIn;

use App\Models\ReadIn\Payout;
use App\Support\Memberships\Money;

/**
 * One payout set beside the ledger (docs/design.md PAY-14): the payout as its payment company reported
 * it, the name of the plugin that reported it, how many charges it carried, which of those are payments
 * here, and what those payments came to. A charge that is a sale read in from the company's own register
 * (PAY-61) is a payment here for this, with the sale's amount. Worked out when asked, never kept.
 */
final readonly class ReconciledPayout
{
    /**
     * @param  Payout  $payout  The payout.
     * @param  string  $day  The day it was paid out, `Y-m-d` in the organization's time zone.
     * @param  string  $pluginName  The name of the plugin that reported it.
     * @param  list<string>  $unmatched  The company's ids of the charges it carried that are no payment here, in the plugin's order.
     * @param  int  $charges  How many charges it carried.
     * @param  int  $onLedger  What the payments here for its charges came to, in its currency, in minor units,
     *                         the sales read in among them.
     */
    public function __construct(
        public Payout $payout,
        public string $day,
        public string $pluginName,
        public array $unmatched,
        public int $charges,
        public int $onLedger,
    ) {}

    /**
     * An amount of the payout's, in its currency.
     *
     * @param  int  $amount  In minor units.
     */
    public function money(int $amount): Money
    {
        return new Money($amount, $this->payout->currency);
    }

    /**
     * Its gross less what the ledger's payments for its charges came to, in minor units.
     */
    public function difference(): int
    {
        return $this->payout->gross - $this->onLedger;
    }
}
