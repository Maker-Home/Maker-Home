<?php

declare(strict_types=1);

namespace App\Support\Money;

/**
 * How many decimals each currency's minor unit has, as ISO 4217 gives them (docs/codingStandards.md,
 * Database and data): the one table on the server, so that nothing else assumes two. Most currencies have
 * two; those with none, three or four are named here. A code ISO 4217 gives no minor unit, as XXX for no
 * currency, is counted in whole units.
 */
final class Currencies
{
    /** The currencies whose minor unit is not a hundredth, with the decimals ISO 4217 gives each. */
    private const array DECIMALS = [
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0,
        'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0,
        'XPF' => 0, 'XXX' => 0,
    ];

    /** The decimals of every other currency. */
    private const int USUAL_DECIMALS = 2;

    /**
     * How many decimals a currency's minor unit has: 2 for USD, where 100 minor units make a whole, 0 for
     * JPY, 3 for KWD.
     *
     * @param  string  $currency  The ISO 4217 code, three capital letters.
     */
    public static function decimals(string $currency): int
    {
        return self::DECIMALS[$currency] ?? self::USUAL_DECIMALS;
    }
}
