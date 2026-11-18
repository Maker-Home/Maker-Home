<?php

declare(strict_types=1);

namespace App\Contracts\Reports;

use App\Enums\Catalogue\VisibilityClass;

/**
 * A report that stands for a list of the API whose operation asks more than the report's own
 * permission (docs/design.md REP-3, ADM-1, SEC-10): a list names no record, so it is opened only by a
 * caller who sees some classes of everyone it could hold, as the list of people asks to see every name.
 * A caller is given the views others share of such a report only where they could open its list, so
 * the report says what its list asks, and the list's operation asks the same.
 */
interface ListReport extends ReportDefinition
{
    /**
     * The visibility classes its list's operation asks the caller to see for everyone, beside the
     * report's own permission, each seen with the permission its class names.
     *
     * @return list<VisibilityClass>
     */
    public function listClasses(): array;
}
