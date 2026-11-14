<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Support\PublicId;

/**
 * One row of a report's result (docs/design.md REP-3, REP-7).
 */
final readonly class ReportRow
{
    /**
     * @param  ?PublicId  $personId  The person it is about; null for a row about nobody, such as a group.
     * @param  list<ReportCell>  $cells  A cell for each column, in the columns' order.
     */
    public function __construct(
        public ?PublicId $personId,
        public array $cells,
    ) {}
}
