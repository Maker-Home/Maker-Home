<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a migration's deferred steps and its cleanup stand as a whole.
 */
enum MigrationStepsState: string
{
    /** A step or the cleanup waits to run, and no process is running them. */
    case Waiting = 'waiting';

    /** A process holds the migration's lock and is running its steps now. */
    case Running = 'running';

    /** Every step and the cleanup succeeded. */
    case Succeeded = 'succeeded';

    /** A step or the cleanup failed or was interrupted: once the cause is fixed, the steps not done are run again. */
    case Failed = 'failed';
}
