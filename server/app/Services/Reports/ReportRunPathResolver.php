<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\PathRecordResolver;
use App\Support\PublicId;
use App\Support\Reports\KeptReportRun;

/**
 * Resolves `reportRunId` in a path (docs/design.md REP-5, REP-8): a kept run, by its id, while it still
 * stands ({@see ReportRuns::find()}), so a run past its hours, or of a schedule since removed, is not
 * found to be read or exported, whether or not the purge has collected it. Whether it is the caller's
 * own is the operation's to ask, since a run is the answer to one caller and no record.
 */
final readonly class ReportRunPathResolver implements PathRecordResolver
{
    /**
     * @param  ReportRuns  $runs  The kept runs.
     */
    public function __construct(private ReportRuns $runs) {}

    /**
     * The run an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?KeptReportRun
    {
        return PublicId::isWellFormed($value) ? $this->runs->find($value) : null;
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
