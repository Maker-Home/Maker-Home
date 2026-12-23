<?php

declare(strict_types=1);

namespace App\Jobs\Imports;

use App\Services\Imports\ImportEngine;
use App\Support\Imports\ImportSettings;
use App\Support\JobQueue\LongQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Tries;

/**
 * Works one import run that was started (MIG-3, MIG-29).
 *
 * The job is pushed in the transaction that writes the run as waiting and names the run, and a run that has
 * left the waiting state is left as it is, so the job is safe to run twice: the second try, after a worker
 * that held it was killed, finds such a run and leaves it, as does a try after a throw that has already
 * failed the run, so the queue settles the job and never fails it for its tries, while a run over its limit
 * is failed at once by the timeout and never tried again, and a run its worker did not finish is failed by
 * the next start of its source, the next run bringing what it missed. A run is one job and cannot be split,
 * since a dry run's placing is one transaction, so it does not keep the job queue's own bounds: its time
 * limit is the one the setting {@see ImportSettings::RUN_SECONDS} gives it, and it goes on the connection of
 * long jobs ({@see LongQueue}), whose worker takes nothing else, since the default connection hands a job
 * held by a killed worker on within minutes and a run's claim says nothing of the queue that sends sign-in
 * links.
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
