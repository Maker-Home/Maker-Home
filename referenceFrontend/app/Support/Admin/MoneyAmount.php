<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * An amount of money as an admin screen shows it and takes it: in whole units of its currency with that
 * currency's own decimals (`25.00 USD`, `2500 JPY`), while the API counts every amount in minor units
 * (docs/codingStandards.md, API). How many minor units make a whole is ISO 4217's: two for most
 * currencies, and the exceptions are listed here. Text is turned into minor units by its digits alone,
 * never through a float, so no amount is rounded on its way to the API.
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

    /**
     * The signs written before an amount on the public pages, by currency: only a sign that names one
     * currency and no other, so a dollar sign is the United States' alone.
     */
    private const array SIGNS = ['USD' => '$', 'EUR' => '€', 'GBP' => '£'];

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
     * An amount as a page shows it, with its currency.
     *
     * @param  int  $amount  The count of minor units the API gives.
     * @param  string  $currency  Its ISO 4217 code.
     */
    public static function shown(int $amount, string $currency): string
    {
        return self::typed($amount, $currency).' '.$currency;
    }

    /**
     * An amount as the calendar and an event's page write it, as a price reads in a shop window: the
     * currency's sign and the amount, with no decimals where they are all nought and a comma between thousands (`$40`, `$12.50`,
     * `$1,000`); for a
     * currency whose sign is not known here, the amount and its code after it (`40 CHF`, `12.50 CHF`).
     * Whether an amount is free is the caller's to say.
     *
     * @param  int  $amount  The count of minor units the API gives.
     * @param  string  $currency  Its ISO 4217 code, the organization's own as readOrganization answers it.
     */
    public static function spoken(int $amount, string $currency): string
    {
        $decimals = self::decimals($currency);
        $typed = self::typed(abs($amount), $currency);
        if ($decimals > 0 && abs($amount) % (10 ** $decimals) === 0) {
            $typed = substr($typed, 0, -($decimals + 1));
        }
        $parts = explode('.', $typed, 2);
        $parts[0] = strrev(implode(',', str_split(strrev($parts[0]), 3)));
        $typed = implode('.', $parts);
        $sign = self::SIGNS[strtoupper($currency)] ?? null;
        $minus = $amount < 0 ? '-' : '';

        return $sign === null ? $minus.$typed.' '.strtoupper($currency) : $minus.$sign.$typed;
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
}
