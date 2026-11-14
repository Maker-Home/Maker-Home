<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Support\Contract\Example;
use App\Support\Memberships\Money as MoneyValue;

/**
 * An amount of money, as the API gives it: a count of minor units and an ISO 4217 code.
 */
#[Example(['amount' => 2500, 'currency' => 'USD'])]
final readonly class Money
{
    /**
     * @param  int  $amount  A count of minor units.
     * @param  string  $currency  An ISO 4217 currency code.
     */
    public function __construct(
        public int $amount,
        public string $currency,
    ) {}

    /**
     * The answer for an amount.
     *
     * @param  MoneyValue  $money  The amount.
     */
    public static function of(MoneyValue $money): self
    {
        return new self($money->amount, $money->currency);
    }
}
