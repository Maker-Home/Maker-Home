<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * The balance the books hold in one payment company's clearing account (docs/design.md QBO-8).
 */
final readonly class AccountingBalance
{
    /**
     * @param  string  $paymentPlugin  The payment plugin's name.
     * @param  int  $amount  The balance, in minor units.
     * @param  string  $currency  Its currency.
     */
    public function __construct(
        public string $paymentPlugin,
        public int $amount,
        public string $currency,
    ) {}
}
