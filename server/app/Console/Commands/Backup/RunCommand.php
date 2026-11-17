<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Enums\Backups\BackupOutcome;
use App\Services\Backups\BackupMaker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh backup run`: make a backup now, of the database and of the audit trail, and send it to the
 * destination (docs/design.md OPS-3, OPS-14). The nightly backup is the same run, made by the scheduler.
 *
 *     mh backup run --for=<person id>
 */
#[Signature('mh:backup:run
    {--for= : The id of the person the backup is made for}')]
#[Description('Create a backup now and send it to the destination')]
final class RunCommand extends BackupCommand
{
    /**
     * Back up.
     *
     * @param  BackupMaker  $maker  Makes the backup.
     */
    public function handle(BackupMaker $maker): int
    {
        $forPerson = $this->forPerson();
        if ($forPerson === null) {
            return self::FAILURE;
        }
        $run = $maker->run($forPerson);
        if ($run->outcome === BackupOutcome::Failed) {
            $this->error('The backup failed: '.$run->detail);

            return self::FAILURE;
        }
        $this->info('Backed up the database. '.self::describe($run));
        $this->line('  '.$run->detail);

        return self::SUCCESS;
    }
}
