<?php

declare(strict_types=1);

namespace App\Support\Memberships;

/**
 * An amount of money: a whole count of minor units of one currency (docs/codingStandards.md, API).
 */
final readonly class Money
{
    /**
     * @param  int  $amount  The count of minor units: 2500 is 25.00 in a currency of two decimals.
     * @param  string  $currency  The ISO 4217 code, three capital letters.
     */
    public function __construct(
        public int $amount,
        public string $currency,
    ) {}
}
