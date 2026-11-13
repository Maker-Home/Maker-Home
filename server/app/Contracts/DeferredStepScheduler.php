<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Database\ForegroundStepScheduler;

/**
 * Puts a database migration's deferred steps on their way (docs/design.md OPS-11, OPS-12).
 *
 * A binding either runs the steps or makes a one-off scheduled job that the next tick of the scheduler
 * picks up; the database part's own runs them at once, in the process that asked, with the disk guard in
 * force ({@see ForegroundStepScheduler}).
 */
interface DeferredStepScheduler
{
    /**
     * Schedule the steps of one migration that are not yet done, or every one of them again.
     *
     * @param  string  $migration  The migration's name, its file name without `.php`.
     * @param  bool  $everyStepAgain  Run every step and the cleanup again, those that had succeeded too:
     *                                the rows are set back to waiting only when the run holds the
     *                                migration's lock.
     * @return list<string> What was done, a line each, for the person who asked.
     */
    public function schedule(string $migration, bool $everyStepAgain = false): array;
}
