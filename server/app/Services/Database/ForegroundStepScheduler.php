<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\DeferredStepScheduler;

/**
 * The database part's own way of putting deferred steps on their way, until the background-work part
 * binds {@see DeferredStepScheduler} to a one-off scheduled job: it runs them at once, in the process
 * that asked, with the disk guard in force, and says so.
 */
final readonly class ForegroundStepScheduler implements DeferredStepScheduler
{
    /**
     * @param  DeferredStepRunner  $runner  Runs the steps.
     */
    public function __construct(private DeferredStepRunner $runner) {}

    /**
     * Run the migration's steps that are not yet done, now.
     *
     * @param  string  $migration  The migration's name.
     * @return list<string>
     */
    #[\Override]
    public function schedule(string $migration): array
    {
        $run = $this->runner->run($migration, false);

        return ["The deferred steps of {$migration} were run now, in this process ({$run->outcome->value}):", ...$run->lines];
    }
}
