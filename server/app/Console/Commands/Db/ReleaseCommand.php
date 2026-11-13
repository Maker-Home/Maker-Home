<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Support\Database\RuntimeEnvironment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh db release`: fold the migrations into a new base file with Laravel's `schema:dump --prune`, which
 * writes `database/schema/` from the database and deletes the migration files it folds in. Run only
 * when the project lead asks, on a development database that matches a fresh install; refused in
 * production. The base file is generated and never edited by hand.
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
     */
    public function handle(RuntimeEnvironment $environment): int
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

        return $this->call('schema:dump', ['--prune' => true]);
    }
}
