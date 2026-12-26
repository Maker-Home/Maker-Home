<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Support\Contract\Example;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportView;

/**
 * A run's result as the caller may see it (REP-7, REP-9): only the rows of people the caller may be given,
 * and of nobody, each person's field shown only where the caller sees its class on them, grouped where the
 * run asked, each group with how many rows it holds; the counts added up over those rows alone, and each
 * money column's total in each currency, as its report gives it, where it is over no row the caller is not
 * given; and the same totals of the period just before, where asked.
 */
#[Example(['rowCount' => 4, 'truncated' => false])]
final readonly class ReportResult
{
    /**
     * @param  list<ReportColumnDefinition>  $columns  The report's columns.
     * @param  list<ReportRow>  $rows  The rows.
     * @param  int  $rowCount  How many rows.
     * @param  list<ReportCell>  $totals  Each column of counts that is added up, with its sum; then each
     *                                    money column's total, one cell for each currency, where the
     *                                    caller is given every row it is over.
     * @param  ?list<ReportCell>  $previousTotals  The same over the period before; null where not asked.
     * @param  bool  $truncated  Whether the run found more rows than one run keeps, so some are not here.
     */
    public function __construct(
        public array $columns,
        public array $rows,
        public int $rowCount,
        public array $totals,
        public ?array $previousTotals,
        public bool $truncated,
    ) {}

    /** The answer for a view. */
    public static function of(ReportView $view): self
    {
        $rows = [];
        foreach ($view->rows as $row) {
            $cells = [];
            foreach ($view->columns as $column) {
                $value = $row->cells[$column->key] ?? null;
                $cells[] = $value instanceof Money ? new ReportCell($column->key, $value->amount, $value->currency) : new ReportCell($column->key, $value);
            }
            $rows[] = new ReportRow($row->personId, $cells, $row->groupCount);
        }

        return new self(
            Report::columns($view->columns),
            $rows,
            count($rows),
            self::totals($view->totals, $view->moneyTotals),
            $view->previousTotals === null ? null : self::totals($view->previousTotals, $view->previousMoneyTotals ?? []),
            $view->truncated,
        );
    }

    /**
     * Totals as cells: the counts, then each money column's amounts, one for each currency.
     *
     * @param  array<string, ?int>  $totals  The counts, by column; null for a column whose cells are all empty.
     * @param  array<string, list<Money>>  $money  The money totals, by column.
     * @return list<ReportCell>
     */
    private static function totals(array $totals, array $money): array
    {
        $cells = [];
        foreach ($totals as $column => $sum) {
            $cells[] = new ReportCell($column, $sum);
        }
        foreach ($money as $column => $amounts) {
            foreach ($amounts as $amount) {
                $cells[] = new ReportCell($column, $amount->amount, $amount->currency);
            }
        }

        return $cells;
    }
}
