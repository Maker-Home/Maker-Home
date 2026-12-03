<?php

declare(strict_types=1);

namespace App\Jobs\Imports;

use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;
use App\Enums\Scheduling\JobParameterType;
use App\Services\Imports\ImportEngine;
use App\Services\Integrations\PluginRegistry;
use App\Support\Refusal;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * The mirror (docs/design.md MIG-6, MIG-29, OPS-12): one full import run of a source, on the schedule a
 * person gives it, so the import runs at a known rate and how fresh the mirror is can be stated. It reads
 * the whole source and ends with the comparison, and is a dry run unless the row says otherwise (MIG-3).
 * It stands beside the built-in job that starts the due run ({@see StartDueImportRuns}): that job starts
 * nothing while the mirror's run is under way, and the mirror's start is refused while the job's run waits
 * or runs. It starts the run as a run on a schedule, with nobody as
 * its starter, and works it in the tick, holding the run lock from before the run is written. Safe to
 * run twice: while a run of the source waits or runs, the start is refused and this tick does nothing
 * but log it. Any other end that is not a finished run, a source gone, a start refused for another
 * reason or a run that failed, is thrown, so the scheduler's row for the tick says it failed.
 */
final readonly class MirrorImport implements SchedulableJob
{
    /**
     * @param  string  $pluginId  The import source's public id.
     * @param  bool  $dryRun  Whether the run writes nothing.
     */
    public function __construct(
        public string $pluginId,
        public bool $dryRun,
    ) {}

    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'imports.mirror';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Runs a full import of one source, a dry run unless told otherwise, so the member system mirrors it.';
    }

    /**
     * The source, required, and whether it is a dry run.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [
            new JobParameter('pluginId', JobParameterType::String, true),
            new JobParameter('dryRun', JobParameterType::Boolean),
        ];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  The source, and whether it is a dry run.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self((string) $arguments->text('pluginId'), $arguments->boolean('dryRun', true));
    }

    /**
     * Start a run and work it.
     *
     * @param  PluginRegistry  $registry  The source.
     * @param  ImportEngine  $engine  Starts the run and works it.
     * @param  LoggerInterface  $log  The log.
     *
     * @throws \RuntimeException When the source is not installed, the start is refused for a reason but
     *                           another run in progress, or the run failed.
     */
    public function handle(PluginRegistry $registry, ImportEngine $engine, LoggerInterface $log): void
    {
        $plugin = $registry->find($this->pluginId);
        if ($plugin === null) {
            throw new \RuntimeException('The mirror names no installed plugin.');
        }
        $run = $engine->runNow($plugin, $this->dryRun, null, null, ImportRunType::Full);
        if ($run instanceof Refusal) {
            if ($run->code === RefusalCode::RunInProgress) {
                $log->info('The mirror did not start a run: another is in progress', ['pluginId' => $this->pluginId]);

                return;
            }
            throw new \RuntimeException('The mirror could not start a run: '.$run->message);
        }
        if ($run->state === ImportRunState::Failed) {
            throw new \RuntimeException('The mirror\'s run failed: '.$run->failure);
        }
    }
}
