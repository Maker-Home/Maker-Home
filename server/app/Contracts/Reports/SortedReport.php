<?php

declare(strict_types=1);

namespace App\Contracts\Reports;

use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportSort;

/**
 * A report of a list that may be run in one of its list's orders (docs/design.md REP-3, API-5): a run, a
 * saved view and a schedule then take `sort`, one of {@see sorts()}, and the definition gives its rows
 * in it ({@see ReportQuery::$sort}). A report that is not one takes no order.
 */
interface SortedReport extends ReportDefinition
{
    /**
     * The orders it may be run in, each a value of its list's `sort`.
     *
     * @return list<ReportSort>
     */
    public function sorts(): array;
}
