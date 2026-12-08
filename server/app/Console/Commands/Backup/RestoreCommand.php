<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Backups\BackupOutcome;
use App\Services\Backups\BackupLibrary;
use App\Services\Backups\BackupRestorer;
use App\Support\Backups\EncryptedBackupReader;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh backup restore`: restore a backup of the database, taken back from the destination, into a named
 * empty database on the database server, for the day a backup is needed (docs/design.md OPS-35, R84). The
 * live database is refused, and so is one that is not empty. What the backup holds and when it was made
 * are printed from its sealed header before the restore starts. The server is then moved to the restored
 * database by its environment, `MH_DB`.
 *
 *     mh backup restore <backup name> --into=<empty database> --for=<person id>
 */
#[Signature('mh:backup:restore
    {name : The backup to restore, by its name}
    {--into= : The empty database to restore it into, never the live one}
    {--for= : The id of the person the restore is made for}')]
#[Description('Restore a backup into a named empty database, never the live one')]
final class RestoreCommand extends RestoringCommand
{
    /**
     * Restore.
     *
     * @param  BackupRestorer  $restorer  Restores it.
     */
    public function handle(BackupRestorer $restorer): int
    {
        $into = $this->option('into');
        if (! is_string($into) || trim($into) === '') {
            $this->error('A restore names the empty database it goes into: give --into=<database>. Nothing was done.');

            return self::FAILURE;
        }
        $forPerson = $this->forPerson();
        if ($forPerson === null) {
            return self::FAILURE;
        }
        $run = $restorer->restore($this->argument('name'), trim($into), $forPerson, function (EncryptedBackupReader $reader, StoredBackup $backup) use ($into): void {
            $this->line('Restoring '.$backup->name.', a backup of the '.BackupLibrary::words($reader->type).' made at '.CarbonImmutable::instance($reader->madeAt)->format('Y-m-d H:i:s').' UTC with backup key version '.$reader->keyVersion.', into '.trim($into).'.');
            $this->line(self::codeVersion($reader));
        });
        if ($run->outcome === BackupOutcome::Failed) {
            $this->error('The restore failed: '.$run->detail);

            return self::FAILURE;
        }
        $this->info('Restored. '.self::describe($run));
        $this->line('  '.$run->detail);

        return self::SUCCESS;
    }
}
