<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Enums\Reports\ReportRunState;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportNotices;
use App\Services\Reports\ReportRuns;
use Psr\Log\LoggerInterface;

/**
 * Works a heavy report's run (docs/design.md REP-8): pushed in the transaction that began the run, so a
 * call rolled back leaves no job, and run in the worker. It asks the definition for the rows, keeps them
 * and tells the person the run was for that it is ready; a key is told nothing and reads it when it
 * asks. A run no longer waiting, or gone, is left as it is, so the job tried again works nothing twice.
 * A definition that throws leaves the run failed, and the fault is logged for an admin.
 */
final class RunHeavyReport extends QueuedJob
{
    /**
     * @param  string  $runId  The public id of the run.
     */
    public function __construct(public readonly string $runId) {}

    /**
     * Work it.
     *
     * @param  ReportRuns  $runs  The kept runs.
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  ReportEngine  $engine  Works the run.
     * @param  ReportNotices  $notices  Tells the person.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ReportRuns $runs, ReportDefinitions $definitions, ReportEngine $engine, ReportNotices $notices, LoggerInterface $log): void
    {
        $run = $runs->find($this->runId);
        if ($run === null || $run->state !== ReportRunState::Waiting) {
            return;
        }
        $definition = $definitions->find($run->reportKey);
        if ($definition === null) {
            $runs->fail($run);
            $log->warning('A heavy report\'s run names a report the catalogue no longer holds', ['runId' => $this->runId, 'reportKey' => $run->reportKey]);

            return;
        }
        try {
            $done = $engine->work($definition, $run);
        } catch (\Throwable $thrown) {
            $runs->fail($run);
            $log->error('A heavy report could not be worked', ['runId' => $this->runId, 'reportKey' => $run->reportKey, 'exception' => $thrown]);

            return;
        }
        $person = $engine->personOf($done);
        if ($person !== null) {
            $notices->runReady($person, $definition->name(), $done);
        }
    }
}
