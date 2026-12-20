<?php

declare(strict_types=1);

namespace App\Jobs\Imports;

use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportRuns;
use App\Support\Imports\ImportSettings;
use App\Support\JobQueue\LongQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Tries;

/**
 * Works one import run that was started (docs/design.md MIG-3, MIG-29, R86). It is pushed in the
 * transaction that writes the run as waiting, and names the run: a run that is no longer waiting is left
 * as it is, so the job is safe to run twice.
 *
 * A run is one job and cannot be split, since a dry run's placing is one transaction, so it does not
 * keep the job queue's own bounds: its time limit is the one {@see ImportRuns} gives it from the setting
 * {@see ImportSettings::RUN_SECONDS}. So it goes on the connection of long jobs ({@see LongQueue}), whose
 * worker takes nothing else: the default connection hands a job held by a killed worker on within
 * minutes, and a run's claim says nothing of the queue that sends sign-in links.
 *
 * It is tried twice. The second try, after a worker that held it was killed, finds a run that is no
 * longer waiting and leaves it, so the queue settles the job and never fails it for its tries; a throw
 * inside a run has already failed the run, so a try after one leaves it too. A run that runs over its
 * limit is failed at once by the timeout and never tried again. A run its worker did not finish is failed
 * by the next start of its source, and the next run brings what it missed.
 */
#[Tries(2)]
#[FailOnTimeout]
final class RunImport implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $importRunId  The run's public id.
     * @param  int  $timeout  The seconds the worker gives it, which Laravel reads from this property.
     */
    public function __construct(
        public readonly string $importRunId,
        public readonly int $timeout,
    ) {
        $this->onConnection(LongQueue::CONNECTION)->onQueue(LongQueue::CONNECTION);
    }

    /**
     * Work the run.
     *
     * @param  ImportEngine  $engine  Works it.
     */
    public function handle(ImportEngine $engine): void
    {
        $engine->run($this->importRunId);
    }
}
