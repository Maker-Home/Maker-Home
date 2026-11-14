<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Enums\Backups\BackupOutcome;
use App\Services\Backups\BackupStatus;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh backup status`: the last good backup, the last backup that holds every stored file whole, the last
 * tested restore, and whether the backup is stale (docs/design.md OPS-36). It changes nothing, so it names nobody. It exits with a failure when the
 * backup is stale or the last restore test failed, so a monitor can run it.
 */
#[Signature('mh:backup:status')]
#[Description('Show the last good backup and the last tested restore')]
final class StatusCommand extends Command
{
    /**
     * Show the state.
     *
     * @param  BackupStatus  $status  The state of the backups.
     */
    public function handle(BackupStatus $status): int
    {
        $state = $status->now();
        $this->line($state->lastGoodBackup === null ? 'Last good backup: none.' : 'Last good backup: '.BackupCommand::describe($state->lastGoodBackup));
        $files = $state->lastWholeStoredFiles;
        $this->line($files === null ? 'Last backup of every stored file whole: none.' : 'Last backup of every stored file whole: '.BackupCommand::describe($files));
        $test = $state->lastRestoreTest;
        $this->line($test === null ? 'Last restore test: none.' : "Last restore test: {$test->outcome->value}, ".BackupCommand::describe($test).' '.$test->detail);
        if ($state->stale) {
            $this->error("The backup is stale: there has been no good backup in the last {$state->staleAfterHours} hours.");
        }

        return $state->stale || $test?->outcome === BackupOutcome::Failed ? self::FAILURE : self::SUCCESS;
    }
}
