<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Services\Reports\Membership\MemberCounts;

/**
 * The members counted at some moments, in order, with the joins and the departures between each moment
 * and the next (docs/design.md REP-4, MEM-6), as {@see MemberCounts} counts them. The members at one
 * moment, with the joins and less the departures after it, are the members at the next. Nothing of it is
 * stored (P6).
 */
final readonly class MemberTally
{
    /**
     * @param  list<int>  $members  How many people were members at each moment.
     * @param  list<int>  $joins  How many were not members at a moment and were at the next, for each moment but the last.
     * @param  list<int>  $departures  How many were members at a moment and were not at the next, for each moment but the last.
     */
    public function __construct(
        public array $members,
        public array $joins,
        public array $departures,
    ) {}
}
