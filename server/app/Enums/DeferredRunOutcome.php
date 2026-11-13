<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How one run of a migration's deferred steps ended.
 */
enum DeferredRunOutcome: string
{
    /** Every step succeeded and the cleanup ran; a cleanup's error is recorded but is still this. */
    case Finished = 'finished';

    /** There was nothing left to run: every step and the cleanup had succeeded. */
    case NothingToRun = 'nothingToRun';

    /** A step failed; it and the steps after it are left for the next run. */
    case Failed = 'failed';

    /** The disk guard refused the run, and every step not yet done is shown as failed. */
    case Refused = 'refused';

    /** Another process holds the migration's lock and is running its steps. */
    case Busy = 'busy';

    /** No migration of that name with deferred steps was found. */
    case Unknown = 'unknown';

    /**
     * Whether a command that ran the steps ends with success.
     */
    public function isSuccess(): bool
    {
        return $this === self::Finished || $this === self::NothingToRun;
    }
}
