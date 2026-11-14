<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * Where an import run is (docs/design.md MIG-3): taken and waiting for a worker, running, finished with
 * its counts and its comparison, or failed, with what it had done kept.
 */
enum ImportRunState: string
{
    /** Taken, and waiting for a worker. */
    case Waiting = 'waiting';

    /** A worker is reading the source. */
    case Running = 'running';

    /** Ended, with its counts and its comparison with the source. */
    case Finished = 'finished';

    /** Stopped by a failure, with what it had done kept. */
    case Failed = 'failed';

    /**
     * Whether a run in this state is still to end, so another run of its source must wait.
     */
    public function isInProgress(): bool
    {
        return $this === self::Waiting || $this === self::Running;
    }
}
