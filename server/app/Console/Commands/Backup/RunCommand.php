<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Contracts\OperatorDetails;
use App\Enums\Backups\BackupOutcome;
use App\Services\Backups\BackupMaker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Psr\Log\LoggerInterface;

/**
 * `mh backup run`: make a backup now, of the database and of the audit trail, and send it to the
 * destination (docs/design.md OPS-3, OPS-14). The nightly backup is the same run, made by the scheduler,
 * and like it names no person (OPS-31); `mh update` runs it first.
 *
 *     mh backup run
 */
#[Signature('mh:backup:run')]
#[Description('Create a backup now and send it to the destination')]
final class RunCommand extends BackupCommand
{
    /**
     * Back up.
     *
     * @param  BackupMaker  $maker  Makes the backup.
     * @param  OperatorDetails  $operator  Where the command was run from.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(BackupMaker $maker, OperatorDetails $operator, LoggerInterface $log): int
    {
        if (! $this->ranBy($operator, $log, 'Backup run')) {
            return self::FAILURE;
        }
        $run = $maker->run();
        if ($run->outcome === BackupOutcome::Failed) {
            $this->error('The backup failed: '.$run->detail);

            return self::FAILURE;
        }
        $this->info('Backed up the database. '.self::describe($run));
        $this->line('  '.$run->detail);

        return self::SUCCESS;
    }
}
