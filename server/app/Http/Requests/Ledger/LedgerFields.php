<?php

declare(strict_types=1);

namespace App\Http\Requests\Ledger;

use App\Support\Memberships\Money;
use Illuminate\Http\Request;
use Illuminate\Validation\Validator;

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

    /** The most lines one refund names. */
    public const int MOST_REFUND_LINES = 50;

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

    /**
     * The rules of what a refund gives back of each line its payment paid, under `lines`, which may be left out.
     *
     * @return array<string, list<string>>
     */
    public static function refundLineRules(): array
    {
        return [
            'lines' => ['sometimes', 'list', 'min:1', 'max:'.self::MOST_REFUND_LINES],
            'lines.*' => ['array'],
            'lines.*.lineId' => ['required', 'string', self::ID_PATTERN],
            'lines.*.amount' => ['required', 'integer:strict', 'min:1', 'max:'.self::MOST_MINOR_UNITS],
        ];
    }

    /**
     * The check the rules of `lines` cannot state: each line is named once, and what goes back of them
     * adds up to the amount.
     *
     * @param  Request  $request  The request, whose `amount.amount` the lines add up to.
     * @return \Closure(Validator): void
     */
    public static function refundLinesCheck(Request $request): \Closure
    {
        return static function (Validator $validator) use ($request): void {
            $lines = $request->input('lines');
            if (! $validator->errors()->isEmpty() || ! is_array($lines)) {
                return;
            }
            $sum = array_sum(array_map(static fn (mixed $line): int => is_array($line) && is_int($line['amount'] ?? null) ? $line['amount'] : 0, $lines));
            $ids = array_map(static fn (mixed $line): mixed => is_array($line) ? ($line['lineId'] ?? null) : null, $lines);
            if ($sum !== $request->input('amount.amount') || count(array_unique($ids, SORT_REGULAR)) !== count($ids)) {
                $validator->errors()->add('lines', 'Each line is named once, and what is refunded of them adds up to the amount.');
            }
        };
    }

    /**
     * What goes back of each line named, as checked by {@see refundLineRules()}; null where none is named.
     *
     * @param  ?array<array-key, mixed>  $lines  The validated `lines`: a list of lines, each with `lineId` and `amount`; null where it was left out.
     * @return ?list<array{lineId: string, amount: int}>
     */
    public static function refundLines(?array $lines): ?array
    {
        if ($lines === null) {
            return null;
        }

        return array_values(array_map(static fn (array $line): array => ['lineId' => (string) $line['lineId'], 'amount' => (int) $line['amount']], $lines));
    }
}
