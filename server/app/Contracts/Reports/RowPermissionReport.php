<?php

declare(strict_types=1);

namespace App\Contracts\Reports;

use App\Enums\Catalogue\Permission;
use App\Support\Reports\ReportRowValues;

/**
 * A report some of whose rows ask a permission besides the report's own ({@see ReportRowValues::$shownWith}),
 * as a row of money read in from a payment company's register asks to see those sales (docs/design.md
 * REP-7). It declares every permission a row may ask, so that a run that was cut, which keeps only some
 * rows, gives no total that may hold a row the reader may not be given. A report that is not one gives no
 * row that asks a permission.
 */
interface RowPermissionReport extends ReportDefinition
{
    /**
     * Every permission a row of it may ask, each once.
     *
     * @return list<Permission>
     */
    public function rowPermissions(): array;
}
