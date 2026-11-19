<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where one deferred step of a migration, or its cleanup, stands as it is shown: its recorded state, with a
 * step recorded as running that no process is running shown as interrupted.
 */
enum MigrationStepState: string
{
    /** Recorded and not yet started, or set back to run again. */
    case Waiting = 'waiting';

    /** Started and not finished, while a process holds its migration's lock. */
    case Running = 'running';

    /** Finished without an error. */
    case Succeeded = 'succeeded';

    /** Finished with an error, or refused by the disk guard before it started. */
    case Failed = 'failed';

    /** Recorded as running with no process holding its migration's lock: its run was cut off, and the next run starts it again. */
    case Interrupted = 'interrupted';
}
