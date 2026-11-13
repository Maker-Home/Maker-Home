<?php

declare(strict_types=1);

namespace App\Jobs\Scheduling;

use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\DeferredRunOutcome;
use App\Enums\Scheduling\JobParameterType;
use App\Services\Database\DeferredStepRunner;
use App\Services\Database\MigrationCatalogue;
use App\Services\Scheduling\ScheduledDeferredSteps;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Runs a migration's deferred steps that are not yet done, then its cleanup, with the disk guard in
 * force (docs/design.md OPS-11, OPS-12). `mh db upgrade` and `mh db redefer` schedule it once, for the
 * next tick ({@see ScheduledDeferredSteps}); a person may schedule it too,
 * which does no more than `mh db redefer`. The migration is found only among the application's own
 * migration files, so no argument can make it read a file from anywhere else, and its steps run only once
 * the migration has applied: a migration still pending, whose `up()` has not run, fails the run with
 * nothing done, its cleanup above all.
 */
final readonly class RunDeferredSteps implements SchedulableJob
{
    /**
     * @param  string  $migration  The migration's name, its file name without `.php`.
     * @param  bool  $everyStepAgain  Whether every step and the cleanup run again, those that succeeded too.
     */
    public function __construct(
        public string $migration,
        public bool $everyStepAgain = false,
    ) {}

    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'database.deferredSteps';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return "Runs a migration's deferred steps that are not yet done, then its cleanup, with the disk guard in force.";
    }

    /**
     * The migration, and whether every step runs again.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [
            new JobParameter('migration', JobParameterType::String, true),
            new JobParameter('everyStepAgain', JobParameterType::Boolean),
        ];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  The migration, and whether every step runs again.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self((string) $arguments->text('migration'), $arguments->boolean('everyStepAgain'));
    }

    /**
     * Run the steps.
     *
     * @param  DeferredStepRunner  $runner  Runs them.
     * @param  MigrationCatalogue  $catalogue  Which migrations have applied.
     * @param  LoggerInterface  $log  The log.
     *
     * @throws \RuntimeException When the migration has not applied, or the steps failed, were refused,
     *                           or the migration is unknown, so the run is recorded as failed; another
     *                           process running them is not a failure.
     */
    public function handle(DeferredStepRunner $runner, MigrationCatalogue $catalogue, LoggerInterface $log): void
    {
        if (! in_array($this->migration, $catalogue->applied(), true)) {
            throw new \RuntimeException("The deferred steps of {$this->migration} were not run: the migration has not applied.");
        }
        $run = $runner->run($this->migration, false, $this->everyStepAgain);
        $log->info('Deferred steps run by the scheduler', ['migration' => $this->migration, 'outcome' => $run->outcome->value]);
        if (in_array($run->outcome, [DeferredRunOutcome::Failed, DeferredRunOutcome::Refused, DeferredRunOutcome::Unknown], true)) {
            throw new \RuntimeException("The deferred steps of {$this->migration} did not finish ({$run->outcome->value}): ".implode(' ', $run->lines));
        }
    }
}
