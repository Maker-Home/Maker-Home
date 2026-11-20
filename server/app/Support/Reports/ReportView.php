<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Memberships\Money;

/**
 * A run's result as one caller may see it (docs/design.md REP-7, REP-9): the rows of the people the
 * permission function gives the caller and of nobody, each cell of a person's field empty where the
 * caller does not see its class on that person, grouped where the run asked, each group with how many
 * rows it holds, the counts added up over those rows alone, and the totals of the period before over the
 * same rule. A money column's total in each currency is its report's own, shown only where the caller
 * is given every row it is over, whole. It says which people it shows, and in which classes, so that the
 * reading can be recorded.
 */
final readonly class ReportView
{
    /**
     * @param  list<ReportColumn>  $columns  The report's columns.
     * @param  list<ReportRowValues>  $rows  The rows the caller sees, grouped where asked.
     * @param  array<string, ?int>  $totals  Each totaled column of whole numbers summed over those rows, by
     *                                       key; null for a column whose cells are all empty.
     * @param  ?array<string, ?int>  $previousTotals  The same of the period before; null where not asked.
     * @param  bool  $truncated  Whether the run found more rows than it keeps.
     * @param  array<string, array{person: Person, classes: list<VisibilityClass>}>  $shown  The people
     *                                                                                       shown, by
     *                                                                                       public id,
     *                                                                                       with the
     *                                                                                       classes of
     *                                                                                       what was shown.
     * @param  array<string, list<Money>>  $moneyTotals  Each totaled money column's total in each
     *                                                   currency, by key, where the caller sees it.
     * @param  ?array<string, list<Money>>  $previousMoneyTotals  The same of the period before; null
     *                                                            where not asked.
     */
    public function __construct(
        public array $columns,
        public array $rows,
        public array $totals,
        public ?array $previousTotals,
        public bool $truncated,
        public array $shown,
        public array $moneyTotals = [],
        public ?array $previousMoneyTotals = null,
    ) {}
}
