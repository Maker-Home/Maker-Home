<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One row of a report's result (REP-3, REP-7).
 */
#[Example(['personId' => null, 'groupCount' => null])]
final readonly class ReportRow
{
    /**
     * @param  ?PublicId  $personId  The person it is about; null for a row about nobody, such as a group.
     * @param  list<ReportCell>  $cells  A cell for each column, in the columns' order.
     * @param  ?int  $groupCount  For a row of a group, how many of the rows the caller is given are in
     *                            it; null for a row that is not a group.
     */
    public function __construct(
        public ?PublicId $personId,
        public array $cells,
        public ?int $groupCount,
    ) {}
}
