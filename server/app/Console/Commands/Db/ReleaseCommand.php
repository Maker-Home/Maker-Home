<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Listeners\Database\InstallDiskProbe;
use App\Services\Database\DiskProbeInstaller;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh db release`: fold the migrations into a new base file with Laravel's `schema:dump --prune`, which
 * writes `database/schema/` from the database and deletes the migration files it folds in. Run only
 * when the project lead asks, on a development database that matches a fresh install; refused in
 * production. The base file is generated and never edited by hand.
 *
 * The disk probe is left out of the base file: the dump keeps no owner and no privilege, so a probe in it
 * would be loaded owned by whoever loads it and executable by everyone. It is removed for the dump and
 * installed again straight after, whatever the dump did, and the loading of a base file installs it as
 * the migration does ({@see InstallDiskProbe}). So the release needs a superuser
 * account, which development has.
 */
#[Signature('mh:db:release
    {--force : Do not ask; needed off a terminal}')]
#[Description('Fold the migrations into a new base file')]
final class ReleaseCommand extends DatabaseCommand
{
    /**
     * Fold the migrations.
     *
     * @param  RuntimeEnvironment  $environment  Where this runs.
     * @param  DiskProbeInstaller  $probe  Takes the disk probe out of the dump and puts it back.
     */
    public function handle(RuntimeEnvironment $environment, DiskProbeInstaller $probe): int
    {
        if ($this->refusedInProduction($environment)) {
            return self::FAILURE;
        }
        if ($this->option('force') !== true) {
            if (! $this->input->isInteractive()) {
                $this->error('mh db release deletes the migration files it folds into the base file: give --force to run it off a terminal.');

                return self::FAILURE;
            }
            if (! $this->confirm('Fold every migration into a new base file and delete their files?', false)) {
                $this->line('Nothing was done.');

                return self::SUCCESS;
            }
        }
        if (! $probe->accountIsSuperuser()) {
            $this->error('mh db release takes the disk probe out of the base file and puts it back, which needs a database superuser; nothing was done.');

            return self::FAILURE;
        }

        $probe->remove();
        try {
            return $this->call('schema:dump', ['--prune' => true]);
        } finally {
            $probe->install();
        }
    }
}
