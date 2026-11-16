<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Backups\BackupFailure;
use App\Support\Backups\BackupKeys;
use App\Support\Backups\ChosenDestination;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * A backup's decrypted contents, handed on a part at a time (docs/design.md OPS-35, R84): the dump of the
 * database in `pg_dump`'s custom format, or the copy of the audit trail as one line of JSON for each
 * entry. It reads a backup exactly as the restore test does, and nothing decrypted is written to disk
 * here. What the backup holds and when it was made are read from its sealed header and told before the
 * first byte. It holds the backup work's lock ({@see BackupWork}), and that it ran is logged, since what
 * it hands on is the whole system's data.
 */
final readonly class BackupDecrypter
{
    /**
     * @param  BackupDestinations  $destinations  Where the backups are.
     * @param  BackupKeySource  $keys  The backups' keys.
     * @param  BackupLibrary  $library  Finds a backup and takes it back.
     * @param  BackupWork  $work  One piece of backup work at a time.
     * @param  PublicIdGenerator  $ids  The run's batch, for its temporary file and its log lines.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private BackupDestinations $destinations,
        private BackupKeySource $keys,
        private BackupLibrary $library,
        private BackupWork $work,
        private PublicIdGenerator $ids,
        private LoggerInterface $log,
    ) {}

    /**
     * Decrypt a backup.
     *
     * @param  string  $name  The backup, by its name.
     * @param  \Closure(EncryptedBackupReader, StoredBackup): void  $starting  Told what the backup is before
     *                                                                         the first byte.
     * @param  \Closure(string): void  $write  Takes each piece of the decrypted contents, in order.
     * @return true|Refusal A refusal with code `unavailable` saying why, when it could not be read whole.
     */
    public function decrypt(string $name, \Closure $starting, \Closure $write): true|Refusal
    {
        $batch = $this->ids->next()->value;
        if (! $this->work->begin()) {
            return $this->refused($batch, $name, 'Another backup, restore or restore test is running now, so nothing was decrypted.');
        }
        $file = $this->work->temporaryFile('decrypt', $batch, 'backup');
        try {
            $destination = $this->destinations->current();
            $keys = $this->keys->keys();
            foreach ([$destination, $keys] as $answer) {
                if ($answer instanceof Refusal) {
                    throw new BackupFailure($answer->message);
                }
            }
            /** @var ChosenDestination $destination */
            /** @var BackupKeys $keys */
            [$backup, $record] = $this->library->find($destination, $name, null);
            $this->library->takeBack($destination, $backup, $record, $file);
            $reader = new EncryptedBackupReader($file, $keys);
            try {
                $this->log->info('A backup is being decrypted to standard output', ['batch' => $batch, 'backup' => $backup->name, 'type' => $reader->type->value]);
                $starting($reader, $backup);
                while (($part = $reader->next()) !== null) {
                    $write($part);
                }
            } finally {
                $reader->close();
            }
            $this->log->info('A backup was decrypted to standard output', ['batch' => $batch, 'backup' => $backup->name]);
        } catch (BackupFailure $failure) {
            return $this->refused($batch, $name, $failure->getMessage());
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            $this->work->end();
        }

        return true;
    }

    /**
     * Log and answer a decryption that did not finish.
     *
     * @param  string  $batch  The run.
     * @param  string  $name  The backup named.
     * @param  string  $reason  Why, for the person.
     */
    private function refused(string $batch, string $name, string $reason): Refusal
    {
        $this->log->warning('A backup was not decrypted', ['batch' => $batch, 'backup' => $name, 'reason' => $reason]);

        return new Refusal(RefusalCode::Unavailable, $reason, 'The backup could not be read whole; nothing after the failure was handed on.');
    }
}
