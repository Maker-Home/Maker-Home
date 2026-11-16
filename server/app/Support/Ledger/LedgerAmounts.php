<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Support\Memberships\Money;

/**
 * An amount of money in words, for a person to read (docs/design.md SEC-59, PAY-13), in the standard form
 * for its currency: the currency's symbol, a comma between thousands and the decimals its currency has, as
 * `$1,000.00` or `-$5.00`; a currency with no symbol here is written with its code after the amount, as
 * `1,000.00 CHF`. It is the server's one formatter for an amount a person reads. ISO 4217 gives most
 * currencies two decimals; the few with none or three are named here.
 */
final class LedgerAmounts
{
    /** The currencies with no minor unit. */
    private const array NO_DECIMALS = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /** The currencies with three decimals. */
    private const array THREE_DECIMALS = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /** The symbols written before an amount, by currency: only one that names one currency and no other. */
    private const array SIGNS = ['USD' => '$', 'CAD' => 'CA$', 'AUD' => 'A$', 'EUR' => '€', 'GBP' => '£'];

    /**
     * The amount in words.
     *
     * @param  Money  $money  The amount.
     */
    public static function words(Money $money): string
    {
        $decimals = in_array($money->currency, self::NO_DECIMALS, true) ? 0 : (in_array($money->currency, self::THREE_DECIMALS, true) ? 3 : 2);
        $units = intdiv(abs($money->amount), 10 ** $decimals);
        $fraction = abs($money->amount) % (10 ** $decimals);
        $text = number_format($units, 0, '.', ',').($decimals > 0 ? '.'.str_pad((string) $fraction, $decimals, '0', STR_PAD_LEFT) : '');

        $minus = $money->amount < 0 ? '-' : '';
        $sign = self::SIGNS[$money->currency] ?? null;

        return $sign === null ? $minus.$text.' '.$money->currency : $minus.$sign.$text;
    }
}
