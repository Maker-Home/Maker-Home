<?php

declare(strict_types=1);

namespace App\Http\Requests\Ledger;

use App\Support\Memberships\Money;

/**
 * The shapes the ledger's inputs share (docs/design.md API-6): a public id, a day, a moment, and an amount
 * of money as a count of minor units with its currency, which the ledger then holds to the organization's
 * own (decision 3 of the plan).
 */
final class LedgerFields
{
    /** What a public id is. */
    public const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /** What a currency code is. */
    public const string CURRENCY_PATTERN = 'regex:/^[A-Z]{3}$/';

    /** A day, `Y-m-d`. */
    public const string DAY_FORMAT = 'date_format:Y-m-d';

    /** The formats a moment is accepted in: ISO 8601 with an offset or `Z`, whole seconds, milliseconds or microseconds. */
    public const string MOMENT_FORMATS = 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /** The most minor units one amount may hold: a billion units of a currency of two decimals. */
    public const int MOST_MINOR_UNITS = 100_000_000_000;

    /** The most characters of a reason or a note. */
    public const int MOST_WORDS = 500;

    /**
     * The rules of an amount of money above nothing under a field.
     *
     * @param  string  $field  The field: `amount`.
     * @return array<string, list<string>>
     */
    public static function moneyRules(string $field): array
    {
        return [
            $field => ['required', 'array'],
            $field.'.amount' => ['required', 'integer:strict', 'min:1', 'max:'.self::MOST_MINOR_UNITS],
            $field.'.currency' => ['required', 'string', self::CURRENCY_PATTERN],
        ];
    }

    /**
     * An amount as checked.
     *
     * @param  array<array-key, mixed>  $money  Its fields, checked by {@see moneyRules()}.
     */
    public static function money(array $money): Money
    {
        return new Money((int) $money['amount'], (string) $money['currency']);
    }
}
