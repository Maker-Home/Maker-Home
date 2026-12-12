<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Contracts\OperatorDetails;
use App\Support\Audit\AuditPathViolation;
use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\EncryptedBackupReader;
use Illuminate\Console\Command;
use Psr\Log\LoggerInterface;

/**
 * What the `mh backup` commands share (docs/design.md OPS-14, OPS-31): a backup or a restore test names
 * no person, as the scheduler's do, and its log line names the host and the operating-system account that
 * ran it ({@see RestoringCommand} for the restores, which name one); and a run's row is printed the same
 * way.
 */
abstract class BackupCommand extends Command
{
    /**
     * Log that a run was started from the command line, with the host and the account at the terminal
     * (OPS-31); false, printed, where the command cannot say who ran it, and so does nothing.
     *
     * @param  OperatorDetails  $operator  Where the command was run from.
     * @param  LoggerInterface  $log  The log.
     * @param  string  $what  What was started, such as `Backup run`.
     */
    protected function ranBy(OperatorDetails $operator, LoggerInterface $log, string $what): bool
    {
        try {
            $log->info($what.' from the command line', ['host' => $operator->host(), 'account' => $operator->account()]);
        } catch (AuditPathViolation $unstated) {
            $this->error($unstated->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Which code made a backup, from its sealed header, and what that asks of a restore: the code checked
     * out at that version, or the migrations that code had not yet brought applied, before the stored
     * files are put back or any other service starts.
     *
     * @param  EncryptedBackupReader  $reader  The backup, opened.
     */
    public static function codeVersion(EncryptedBackupReader $reader): string
    {
        return $reader->codeVersion === null
            ? 'The backup does not say which version of the code created it: run ./mh db status and apply what is pending before anything else starts.'
            : "It was created by the code at commit {$reader->codeVersion}: check that version out, or run ./mh db status and apply what is pending, before anything else starts.";
    }

    /**
     * When a run ended, and where its backup is, in one line.
     *
     * @param  BackupRunRecord  $run  The run.
     */
    public static function describe(BackupRunRecord $run): string
    {
        $where = $run->name === null ? '' : " {$run->name}, {$run->sizeBytes} bytes, at {$run->destination} ({$run->location}).";

        return $run->finishedAt->format('Y-m-d H:i:s').' UTC:'.$where;
    }
}
