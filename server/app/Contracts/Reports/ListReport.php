<?php

declare(strict_types=1);

namespace App\Contracts\Reports;

use App\Enums\Catalogue\Permission;

/**
 * A report that stands for a list of the API whose operation asks more than the report's own
 * permission (docs/design.md REP-3, ADM-1, SEC-10): a list names no record, so it is opened only by a
 * caller who holds some permissions for everyone it could hold, as the list of people asks the
 * permission to view people. A caller is given the views others share of such a report only where they
 * could open its list, and a run's rows as the list gives them, so the report says what its list asks,
 * and the list's operation asks the same.
 */
interface ListReport extends ReportDefinition
{
    /**
     * The permissions its list's operation asks the caller to hold for every record, beside the report's
     * own permission.
     *
     * @return list<Permission>
     */
    public function listPermissions(): array;
}
