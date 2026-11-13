<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where one deferred step of a database migration stands, as its `migration_steps` row records it.
 */
enum DeferredStepState: string
{
    /** Recorded and not yet started, or set back to run again. */
    case Waiting = 'waiting';

    /** Started and not finished. Without a living holder of the migration's lock it was interrupted. */
    case Running = 'running';

    /** Finished without an error. */
    case Succeeded = 'succeeded';

    /** Finished with an error, or refused by the disk guard before it started. */
    case Failed = 'failed';
}
