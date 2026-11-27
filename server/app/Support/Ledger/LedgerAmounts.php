<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Support\Memberships\Money;
use App\Support\Money\Currencies;

/**
 * An amount of money in words, for a person to read (docs/design.md SEC-59, PAY-13), in the standard form
 * for its currency: the currency's symbol, a comma between thousands and the decimals its currency has, as
 * `$1,000.00` or `-$5.00`; a currency with no symbol here is written with its code after the amount, as
 * `1,000.00 CHF`. It is the server's one formatter for an amount a person reads. How many decimals a
 * currency has is the server's one table's, {@see Currencies::decimals()}.
 */
final class LedgerAmounts
{
    /** The symbols written before an amount, by currency: only one that names one currency and no other. */
    private const array SIGNS = ['USD' => '$', 'CAD' => 'CA$', 'AUD' => 'A$', 'EUR' => '€', 'GBP' => '£'];

    /**
     * The amount in words.
     *
     * @param  Money  $money  The amount.
     */
    public static function words(Money $money): string
    {
        $decimals = Currencies::decimals($money->currency);
        $units = intdiv(abs($money->amount), 10 ** $decimals);
        $fraction = abs($money->amount) % (10 ** $decimals);
        $text = number_format($units, 0, '.', ',').($decimals > 0 ? '.'.str_pad((string) $fraction, $decimals, '0', STR_PAD_LEFT) : '');

        $minus = $money->amount < 0 ? '-' : '';
        $sign = self::SIGNS[$money->currency] ?? null;

        return $sign === null ? $minus.$text.' '.$money->currency : $minus.$sign.$text;
    }
}
