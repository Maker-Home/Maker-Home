<?php

declare(strict_types=1);

namespace App\Http\Resources\AccountingPostings;

use App\Http\Resources\Memberships\Money;
use App\Support\Accounting\ClearingBalance;
use App\Support\Contract\Example;

/**
 * One payment company's clearing account, here and in the books (QBO-8, QBO-7): no verdict,
 * for a person to compare at month end.
 */
#[Example(['paymentPlugin' => 'Sample Pay'])]
final readonly class AccountingBalanceLine
{
    /**
     * @param  string  $paymentPlugin  The payment plugin, by its name.
     * @param  Money  $expected  What the company holds and has not paid out, worked out here from what was posted.
     * @param  ?Money  $books  The books' own balance of the clearing account; null where the plugin does not read it or could not now.
     */
    public function __construct(
        public string $paymentPlugin,
        public Money $expected,
        public ?Money $books,
    ) {}

    /**
     * The answer for a balance.
     *
     * @param  ClearingBalance  $balance  The balance.
     */
    public static function of(ClearingBalance $balance): self
    {
        return new self($balance->paymentPlugin, new Money($balance->expected, $balance->currency), $balance->books === null ? null : new Money($balance->books, $balance->currency));
    }
}
