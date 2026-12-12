<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\PathRecordResolver;
use App\Models\Reports\ReportSchedule;

/**
 * Resolves `reportScheduleId` in a path (docs/design.md REP-5): a schedule, by its id.
 */
final readonly class ReportSchedulePathResolver implements PathRecordResolver
{
    /**
     * @param  ReportSchedules  $schedules  The schedules.
     */
    public function __construct(private ReportSchedules $schedules) {}

    /**
     * The schedule an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ReportSchedule
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $value) === 1 ? $this->schedules->find($value) : null;
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
