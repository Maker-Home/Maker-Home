<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Puts a database migration's deferred steps on their way (docs/design.md OPS-11, OPS-12).
 *
 * The background-work part binds this to make a one-off scheduled job that the next tick of the
 * scheduler picks up. Until it does, the database part's own binding runs the steps at once, in the
 * process that asked, with the disk guard in force.
 */
interface DeferredStepScheduler
{
    /**
     * Schedule the steps of one migration that are not yet done.
     *
     * @param  string  $migration  The migration's name, its file name without `.php`.
     * @return list<string> What was done, a line each, for the person who asked.
     */
    public function schedule(string $migration): array;
}
