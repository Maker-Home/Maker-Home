<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\PathRecordResolver;
use App\Support\Reports\KeptReportRun;

/**
 * Resolves `reportRunId` in a path (docs/design.md REP-8): a kept run, by its id. Whether it is the
 * caller's own is the operation's to ask, since a run is the answer to one caller and no record.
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
        return preg_match('/^[0-9A-Za-z]{22}$/', $value) === 1 ? $this->runs->find($value) : null;
    }
}
