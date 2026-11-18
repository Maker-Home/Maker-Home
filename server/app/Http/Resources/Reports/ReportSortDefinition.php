<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Enums\Catalogue\Permission;

/**
 * One order a list's report may be run in (docs/design.md REP-3, API-5): a value of its list's own
 * `sort`, a leading minus from last to first.
 */
final readonly class ReportSortDefinition
{
    /**
     * @param  string  $value  The value, as a run, a saved view and a schedule take it in `sort`.
     * @param  list<Permission>  $shownWith  Every permission a run in it asks for everyone, each of them
     *                                       needed: the one that shows the class of the field it orders
     *                                       by. Empty for an order on nothing of a person.
     */
    public function __construct(
        public string $value,
        public array $shownWith,
    ) {}
}
