<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Money;

/**
 * An amount of money as every page shows it and as a form takes it. Shown, an amount is written in the
 * standard form for its currency: the currency's symbol, a comma between thousands and the currency's own
 * decimals (`$1,000.00`, `$15.00`, `€12.50`); a currency with no symbol here is written with its code after
 * the amount (`1,000.00 CHF`, `2,500 JPY`). This is the one formatter of the frontend for an amount a
 * person reads. In a form's field, an amount is its whole units with the currency's decimals and nothing
 * else (`1000.00`). The API counts every amount in minor units (docs/codingStandards.md, API). How many
 * minor units make a whole is ISO 4217's: two for most currencies, and the exceptions are listed here, a
 * copy of the server's table, which is the one truth; a test of the server holds the two the same.
 * Text is turned into minor units by its digits alone, never through a float, so no amount is rounded on
 * its way to the API.
 */
final class MoneyAmount
{
    /** The currencies whose minor unit is not a hundredth, with the number of decimals ISO 4217 gives each. */
    private const array DECIMALS = [
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0,
        'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0,
        'XPF' => 0, 'XXX' => 0,
    ];

    /** The symbols written before an amount, by currency: only one that names one currency and no other. */
    private const array SIGNS = ['USD' => '$', 'CAD' => 'CA$', 'AUD' => 'A$', 'EUR' => '€', 'GBP' => '£'];

    /** The most digits a typed amount may have before its decimals, so that its minor units fit an integer. */
    private const int MOST_WHOLE_DIGITS = 12;

    /**
     * How many decimals the currency's minor unit has.
     *
     * @param  string  $currency  Its ISO 4217 code.
     */
    public static function decimals(string $currency): int
    {
        return self::DECIMALS[strtoupper($currency)] ?? 2;
    }

    /**
     * An amount as a person reads it: the currency's symbol, a comma between thousands and the currency's
     * decimals (`$1,000.00`, `-$5.00`), or, for a currency with no symbol here, the amount and its code
     * after it (`1,000.00 CHF`). Whether an amount is free is the caller's to say.
     *
     * @param  int  $amount  The count of minor units the API gives.
     * @param  string  $currency  Its ISO 4217 code.
     */
    public static function shown(int $amount, string $currency): string
    {
        $parts = explode('.', self::typed(abs($amount), $currency), 2);
        $parts[0] = strrev(implode(',', str_split(strrev($parts[0]), 3)));
        $written = implode('.', $parts);
        $sign = self::SIGNS[strtoupper($currency)] ?? null;
        $minus = $amount < 0 ? '-' : '';

        return $sign === null ? $minus.$written.' '.strtoupper($currency) : $minus.$sign.$written;
    }

    /**
     * An amount as a form's field holds it: whole units with the currency's decimals, and no currency.
     *
     * @param  int  $amount  The count of minor units.
     * @param  string  $currency  Its ISO 4217 code.
     */
    public static function typed(int $amount, string $currency): string
    {
        $decimals = self::decimals($currency);
        $digits = str_pad((string) abs($amount), $decimals + 1, '0', STR_PAD_LEFT);
        $whole = $decimals === 0 ? $digits : substr($digits, 0, -$decimals).'.'.substr($digits, -$decimals);

        return ($amount < 0 ? '-' : '').$whole;
    }

    /**
     * The minor units an amount typed in whole units stands for.
     *
     * @param  string  $typed  What was typed: digits, and a point with at most the currency's decimals.
     * @param  string  $currency  Its ISO 4217 code.
     * @return ?int Null where the text is not an amount of that currency: not digits, more decimals than
     *              its minor unit has, or more digits than this frontend sends.
     */
    public static function minorUnits(string $typed, string $currency): ?int
    {
        $decimals = self::decimals($currency);
        $pattern = '/^(\d{1,'.self::MOST_WHOLE_DIGITS.'})'.($decimals === 0 ? '' : '(?:\.(\d{1,'.$decimals.'}))?').'$/';
        if (preg_match($pattern, trim($typed), $parts) !== 1) {
            return null;
        }

        return (int) ($parts[1].str_pad($parts[2] ?? '', $decimals, '0'));
    }

    /**
     * One amount less another of the same currency: the frontend's one subtraction of money, for a figure
     * a page shows that its answer does not give.
     *
     * @param  Money  $amount  The amount.
     * @param  Money  $taken  What is taken from it.
     *
     * @throws \InvalidArgumentException When the two are of different currencies.
     */
    public static function less(Money $amount, Money $taken): Money
    {
        if ($amount->currency !== $taken->currency) {
            throw new \InvalidArgumentException("Money is worked in one currency, and {$taken->currency} is not {$amount->currency}.");
        }

        return new Money($amount->amount - $taken->amount, $amount->currency);
    }

    /**
     * The whole percent, rounded to the nearest, by which an amount falls below a number of times another of
     * the same currency: `1 - amount / (times * than)`, for a saving a page shows that its answer does not
     * give. Below zero where it is more; null where what it is set against is nothing.
     *
     * @param  Money  $amount  The amount.
     * @param  Money  $than  The amount it is set against, once.
     * @param  int  $times  How many times of it, at least 1.
     *
     * @throws \InvalidArgumentException When the two are of different currencies.
     */
    public static function percentBelow(Money $amount, Money $than, int $times): ?int
    {
        if ($amount->currency !== $than->currency) {
            throw new \InvalidArgumentException("Money is worked in one currency, and {$than->currency} is not {$amount->currency}.");
        }
        $whole = $than->amount * $times;

        return $whole <= 0 ? null : (int) round(100 * (1 - $amount->amount / $whole));
    }
}
