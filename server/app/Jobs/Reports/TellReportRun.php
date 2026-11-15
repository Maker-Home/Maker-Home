<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Enums\Reports\ReportRunState;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportNotices;
use App\Services\Reports\ReportRuns;

/**
 * Tells the person a heavy report's run was for how it ended (docs/design.md REP-8): ready, or that it
 * could not be made. It is a job of its own, kept apart from the long work that is tried once, so a
 * message a transport cannot take now is handed over by a later try of this job, the notifier sending
 * nothing twice for one run. A run for a key, a run still waiting or gone, and a person merged away are
 * told nothing.
 */
final class TellReportRun extends QueuedJob
{
    /**
     * @param  string  $runId  The public id of the run.
     */
    public function __construct(public readonly string $runId) {}

    /**
     * Tell them.
     *
     * @param  ReportRuns  $runs  The kept runs.
     * @param  ReportDefinitions  $definitions  The report's name.
     * @param  ReportEngine  $engine  The run's person.
     * @param  ReportNotices  $notices  Tells the person.
     */
    public function handle(ReportRuns $runs, ReportDefinitions $definitions, ReportEngine $engine, ReportNotices $notices): void
    {
        $run = $runs->find($this->runId);
        $person = $run === null ? null : $engine->personOf($run);
        if ($run === null || $person === null || $run->state === ReportRunState::Waiting) {
            return;
        }
        $name = $definitions->find($run->reportKey)?->name() ?? $run->reportKey;
        if ($run->state === ReportRunState::Done) {
            $notices->runReady($person, $name, $run);

            return;
        }
        $notices->runFailed($person, $name, $run);
    }
}
