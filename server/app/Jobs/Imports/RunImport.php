<?php

declare(strict_types=1);

namespace App\Jobs\Imports;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Imports\ImportEngine;

/**
 * Works one import run that was started (docs/design.md MIG-3, MIG-29). It is pushed in the transaction
 * that writes the run as waiting, and names the run: a run that is no longer waiting, or whose source
 * another worker is working, is left as it is, so the job is safe to run twice.
 */
final class RunImport extends QueuedJob
{
    /**
     * @param  string  $importRunId  The run's public id.
     */
    public function __construct(public readonly string $importRunId) {}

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
