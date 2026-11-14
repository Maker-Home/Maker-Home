<?php

declare(strict_types=1);

namespace App\Jobs\Imports;

use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportRuns;
use App\Support\Imports\ImportSettings;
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
 * {@see ImportSettings::RUN_SECONDS}, and it is tried once. So it goes by a connection and a queue of its
 * own, whose worker takes nothing else: the default connection hands a job held by a killed worker on
 * within minutes, and a run's claim says nothing of the queue that sends sign-in links. A run its worker
 * did not finish is failed by the next start of its source, and the next run brings what it missed.
 */
#[Tries(1)]
#[FailOnTimeout]
final class RunImport implements ShouldQueue
{
    use Queueable;

    /** The queue connection, and its queue, that import runs alone go by (config/queue.php). */
    public const string CONNECTION = 'imports';

    /**
     * @param  string  $importRunId  The run's public id.
     * @param  int  $timeout  The seconds the worker gives it, which Laravel reads from this property.
     */
    public function __construct(
        public readonly string $importRunId,
        public readonly int $timeout,
    ) {
        $this->onConnection(self::CONNECTION)->onQueue(self::CONNECTION);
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
