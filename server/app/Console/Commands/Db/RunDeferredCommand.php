<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Services\Database\DeferredStepRunner;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\DiskGuard;
use App\Services\Database\MigrationCatalogue;
use App\Support\Database\ByteSize;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh db run-deferred [name]`: run a migration's deferred steps now, in the foreground, every one of
 * them and then its cleanup, with each result printed as it comes.
 *
 * The disk guard is waived: a person has chosen this moment, and is shown the free disk the host reports
 * and what each step declares before anything runs. It is for work the person wants to watch and time,
 * such as a table rebuild that holds up writes to the table while it runs.
 */
#[Signature('mh:db:run-deferred
    {name? : The migration, or enough of its name to pick it out}
    {--path=* : Another folder of migrations, as an absolute path}')]
#[Description('Run a migration\'s deferred steps now, in the foreground, disk guard waived')]
final class RunDeferredCommand extends DatabaseCommand
{
    /**
     * Run them.
     *
     * @param  MigrationCatalogue  $catalogue  The migrations.
     * @param  DeferredStepStore  $store  The deferred steps.
     * @param  DeferredStepRunner  $runner  Runs them.
     * @param  DiskGuard  $guard  The free disk and the figures.
     */
    public function handle(MigrationCatalogue $catalogue, DeferredStepStore $store, DeferredStepRunner $runner, DiskGuard $guard): int
    {
        if (! $this->registerFolders($catalogue, $this->option('path'))) {
            return self::FAILURE;
        }
        $migration = $this->chooseMigration($catalogue, $this->argument('name'), $store->migrations(), 'Run the deferred steps of which migration now?');
        if ($migration === null) {
            return self::FAILURE;
        }
        $definition = $catalogue->deferred($migration);
        if ($definition === null) {
            $this->error("The file of {$migration} is not here, or it has no deferred steps.");

            return self::FAILURE;
        }
        $this->line("Running the deferred steps of {$migration} now:");
        foreach ($definition->deferredSteps() as $index => $step) {
            $declared = '';
            if ($step->needsFreeBytes !== null) {
                try {
                    $declared = ' (declares '.ByteSize::format(ByteSize::parse($step->needsFreeBytes)).' of disk)';
                } catch (\InvalidArgumentException $failure) {
                    $declared = ' (its free disk figure cannot be read: '.$failure->getMessage().')';
                }
            }
            $this->line('  '.($index + 1).'. '.$step->description.$declared);
        }
        $this->line($guard->describe());
        $this->line('The disk guard is waived: you chose this moment.');

        $store->resetToWaiting($migration);
        $run = $runner->run($migration, true, function (string $line): void {
            $this->line('  '.$line);
        });
        $this->line("Done: {$run->outcome->value}.");

        return $this->exitCodeOf($run);
    }
}
