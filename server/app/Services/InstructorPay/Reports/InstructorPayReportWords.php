<?php

declare(strict_types=1);

namespace App\Services\InstructorPay\Reports;

use App\Support\InstructorPay\PayTerms;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportNumber;

/**
 * What the reports on instructor pay say alike (docs/design.md INS-8, REP-1): the written definition of
 * each word they share, the word for a class's arrangement, how hours are written and how amounts are
 * added up, so that each is defined once and shown the same way in each.
 */
final class InstructorPayReportWords
{
    /** The word for a class with no arrangement set, beside the arrangement types' own. */
    public const string NOT_SET = 'notSet';

    /**
     * The definitions of the words every report on instructor pay uses.
     *
     * @return list<ReportNumber>
     */
    public static function numbers(): array
    {
        return [
            new ReportNumber('Line', 'One amount an instructor earned for a class: worked out when the class\'s attendance was submitted, or a correction added later. A line counts from the moment it was made.'),
            new ReportNumber('Approved', 'A line the treasurer approved, counted from the moment of the approval.'),
            new ReportNumber('Paid', 'A line on a payment recorded by the end of the day whose day paid is that day or before, and not voided by then. A voided payment is kept, and its lines are owed again from the moment of the void.'),
            new ReportNumber('Owed', 'Approved and not paid.'),
            new ReportNumber('Class', 'A class whose name and program are shown as they are now.'),
        ];
    }

    /**
     * The word for a class's arrangement: its type, or `notSet` where none was set.
     *
     * @param  ?PayTerms  $terms  The terms; null for none set.
     */
    public static function arrangement(?PayTerms $terms): string
    {
        return $terms === null ? self::NOT_SET : $terms->type->value;
    }

    /**
     * Seconds written as hours to two places: `1.50`.
     *
     * @param  int  $seconds  The seconds.
     */
    public static function hours(int $seconds): string
    {
        return number_format($seconds / 3600, 2, '.', '');
    }

    /**
     * Amounts added up by column, each currency apart, in the order of the currencies.
     *
     * @param  list<array<string, Money|mixed>>  $rows  The rows, each a money cell by column.
     * @param  list<string>  $columns  The columns to add up.
     * @return array<string, list<Money>>
     */
    public static function totals(array $rows, array $columns): array
    {
        $sums = [];
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $money = $row[$column] ?? null;
                if ($money instanceof Money) {
                    $sums[$column][$money->currency] = ($sums[$column][$money->currency] ?? 0) + $money->amount;
                }
            }
        }
        $totals = [];
        foreach ($sums as $column => $byCurrency) {
            ksort($byCurrency);
            $totals[$column] = array_map(static fn (string|int $currency, int $amount): Money => new Money($amount, (string) $currency), array_keys($byCurrency), array_values($byCurrency));
        }

        return $totals;
    }
}
