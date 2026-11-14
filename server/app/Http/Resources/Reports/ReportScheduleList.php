<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

/**
 * One page of the report schedules (docs/design.md REP-5, API-5).
 */
final readonly class ReportScheduleList
{
    /**
     * @param  list<ReportSchedule>  $items  The schedules, the oldest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
