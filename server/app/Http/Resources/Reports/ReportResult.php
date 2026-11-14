<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Support\Reports\ReportView;

/**
 * A run's result as the caller may see it (docs/design.md REP-7, REP-9): only the rows of people the
 * caller may be given, and of nobody, each person's field shown only where the caller sees its class on
 * them, grouped where the run asked; the totals over those rows alone; and the totals of the period just
 * before, where they were asked.
 */
final readonly class ReportResult
{
    /**
     * @param  list<ReportColumnDefinition>  $columns  The report's columns.
     * @param  list<ReportRow>  $rows  The rows.
     * @param  int  $rowCount  How many rows.
     * @param  list<ReportCell>  $totals  Each column that is added up, with its sum.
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

    /**
     * The answer for a view.
     *
     * @param  ReportView  $view  The view.
     */
    public static function of(ReportView $view): self
    {
        $rows = [];
        foreach ($view->rows as $row) {
            $cells = [];
            foreach ($view->columns as $column) {
                $cells[] = new ReportCell($column->key, $row->cells[$column->key] ?? null);
            }
            $rows[] = new ReportRow($row->personId, $cells);
        }

        return new self(
            Report::columns($view->columns),
            $rows,
            count($rows),
            self::totals($view->totals),
            $view->previousTotals === null ? null : self::totals($view->previousTotals),
            $view->truncated,
        );
    }

    /**
     * Totals as cells.
     *
     * @param  array<string, int>  $totals  By column.
     * @return list<ReportCell>
     */
    private static function totals(array $totals): array
    {
        $cells = [];
        foreach ($totals as $column => $sum) {
            $cells[] = new ReportCell($column, $sum);
        }

        return $cells;
    }
}
