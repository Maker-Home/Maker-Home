<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Backups\BackupOutcome;
use App\Services\Backups\BackupRestorer;
use App\Support\Backups\EncryptedBackupReader;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh backup restore-files`: put back the stored files made with a backup, once the server runs on the
 * database that backup was restored into (docs/design.md OPS-3, OPS-35, SEC-17). Each file the database
 * records and its storage provider does not hold is put back there, from the backup; no record changes,
 * and it can be run again. It fails while any record's file is still not held, and names them.
 *
 *     mh backup restore-files <backup name> --for=<person id>
 */
#[Signature('mh:backup:restore-files
    {name : The backup of the database that was restored, by its name}
    {--for= : The id of the person it is done for}')]
#[Description('Put back the stored files made with a backup, once the server runs on the database it was restored into')]
final class RestoreFilesCommand extends BackupCommand
{
    /**
     * Put them back.
     *
     * @param  BackupRestorer  $restorer  Puts them back.
     */
    public function handle(BackupRestorer $restorer): int
    {
        $forPerson = $this->forPerson();
        if ($forPerson === null) {
            return self::FAILURE;
        }
        $run = $restorer->restoreFiles($this->argument('name'), $forPerson, function (EncryptedBackupReader $reader, StoredBackup $backup): void {
            $this->line('Putting back the stored files of '.$backup->name.', made at '.CarbonImmutable::instance($reader->madeAt)->format('Y-m-d H:i:s').' UTC with backup key version '.$reader->keyVersion.'.');
        });
        if ($run->outcome === BackupOutcome::Failed) {
            $this->error('Not every stored file is back: '.$run->detail);

            return self::FAILURE;
        }
        $this->info('Put back. '.self::describe($run));
        $this->line('  '.$run->detail);

        return self::SUCCESS;
    }
}
