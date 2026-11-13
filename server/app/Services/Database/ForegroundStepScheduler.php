<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\DeferredStepScheduler;

/**
 * The database part's own way of putting deferred steps on their way, bound when no other part binds
 * {@see DeferredStepScheduler}: it runs them at once, in the process that asked, with the disk guard in
 * force, and says so.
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
     * @param  bool  $everyStepAgain  Whether every step and the cleanup run again.
     * @return list<string>
     */
    #[\Override]
    public function schedule(string $migration, bool $everyStepAgain = false): array
    {
        $run = $this->runner->run($migration, false, $everyStepAgain);

        return ["The deferred steps of {$migration} were run now, in this process ({$run->outcome->value}):", ...$run->lines];
    }
}
