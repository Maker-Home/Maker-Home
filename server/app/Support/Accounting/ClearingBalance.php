<?php

declare(strict_types=1);

namespace App\Support\Accounting;

/**
 * One payment company's clearing account, here and in the books (docs/design.md QBO-8).
 */
final readonly class ClearingBalance
{
    /**
     * @param  string  $paymentPlugin  The payment plugin's name.
     * @param  string  $currency  The currency.
     * @param  int  $expected  What the company holds and has not paid out, worked out here, in minor units.
     * @param  ?int  $books  The books' own balance, in minor units; null where the plugin does not read it or could not now.
     */
    public function __construct(
        public string $paymentPlugin,
        public string $currency,
        public int $expected,
        public ?int $books,
    ) {}
}
