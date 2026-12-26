<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Enums\Catalogue\Permission;
use App\Support\Contract\Example;

/**
 * One order a list's report may be run in (REP-3, API-5): a value of its list's own `sort`, a leading minus
 * from last to first.
 */
#[Example(['value' => '-members', 'requiredPermissions' => []])]
final readonly class ReportSortDefinition
{
    /**
     * @param  string  $value  The value, as a run, a saved view and a schedule take it in `sort`.
     * @param  list<Permission>  $requiredPermissions  The permissions a run in it asks, every one of them
     *                                                 needed for everyone, unlike a list's `x-shownWith`,
     *                                                 where any one is enough: the one that shows the class
     *                                                 of the field it orders by. Empty for an order on
     *                                                 nothing of a person.
     */
    public function __construct(
        public string $value,
        public array $requiredPermissions,
    ) {}
}
