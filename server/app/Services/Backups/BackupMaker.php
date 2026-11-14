<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StoredBackup;
use App\Contracts\SettingsReader;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunKind;
use App\Enums\Integrations\BackupKind;
use App\Services\Files\StoredFilesBackup;
use App\Support\Backups\BackupFailure;
use App\Support\Backups\BackupKey;
use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\BackupSettings;
use App\Support\Backups\ChosenDestination;
use App\Support\Backups\DatabaseAddress;
use App\Support\Backups\EncryptedBackupWriter;
use App\Support\Backups\PostgresTools;
use App\Support\Backups\TableCounts;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Makes a backup (docs/design.md OPS-3, OPS-30, OPS-34, AUD-6, D156): the database, dumped by `pg_dump`
 * in its custom format, the copy of the audit trail, and the stored files the database records, each
 * encrypted as a stream with the backups' own key and handed to the destination.
 *
 * The stored files are those the database records in the backup's own snapshot, read from their storage
 * providers once the snapshot is closed, as {@see StoredFilesBackup} writes them: a file its provider does
 * not give is said in the backup and reported, and never fails the database's backup.
 *
 * All are read in one snapshot of the database, which a read-only transaction exports for `pg_dump`,
 * and in the same snapshot each table's rows are counted, for the restore test to compare, and the trail
 * is checked against the last good copy of it sent to the same destination: it must still hold that copy's last entry, at its place and
 * with its fingerprint, or the run fails, so entries removed from the end of the trail show at the next
 * backup. The dump goes from `pg_dump`'s output straight into the encrypting writer, so the only file it
 * makes is encrypted, in the temporary folder, and is removed once the destination has its copy, whatever
 * happens.
 *
 * A run holds the backup work's lock ({@see BackupWork}) for its whole length, and one that finds it
 * taken is recorded as failed and makes nothing. Each run is two rows of `backup_runs`, one a file,
 * sharing the run's batch; a run that fails is one row for the database, and whatever it had stored is
 * removed again from a destination that removes. A failure is logged at error before it is recorded,
 * which is how it reaches the system faults queue (LOG-4, QUE-3) even when the database is what failed.
 * The destination keeps the newest of each kind as the setting says, when it declares that it lists and
 * removes; which to keep is the core's decision, never the destination's. When it refuses a file, the
 * older backups beyond one fewer than the setting keeps are removed first and the file is offered once
 * more, so a full folder makes room for the night's backup; a file of the run itself is never removed.
 */
final readonly class BackupMaker
{
    /**
     * @param  BackupDestinations  $destinations  Where backups go.
     * @param  BackupKeySource  $keys  The backups' key.
     * @param  PostgresTools  $tools  `pg_dump`.
     * @param  AuditTrailCopies  $auditCopies  Writes the copy of the audit trail.
     * @param  BackupRuns  $runs  The record of runs.
     * @param  BackupWork  $work  One piece of backup work at a time.
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  PublicIdGenerator  $ids  The run's batch.
     * @param  SettingsReader  $settings  How many backups are kept.
     * @param  ClockInterface  $clock  When.
     * @param  LoggerInterface  $log  The log.
     * @param  StoredFilesBackup  $storedFiles  Writes the stored files.
     */
    public function __construct(
        private BackupDestinations $destinations,
        private BackupKeySource $keys,
        private PostgresTools $tools,
        private AuditTrailCopies $auditCopies,
        private BackupRuns $runs,
        private BackupWork $work,
        private ConnectionResolverInterface $connections,
        private PublicIdGenerator $ids,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private StoredFilesBackup $storedFiles,
    ) {}

    /**
     * Make a backup now and send it to the destination.
     *
     * @param  ?PublicId  $forPerson  The person it is made for, when a person asked for it.
     * @return BackupRunRecord The database's row, as recorded: its outcome says whether it succeeded.
     */
    public function run(?PublicId $forPerson = null): BackupRunRecord
    {
        $batch = $this->ids->next()->value;
        $startedAt = $this->now();
        if (! $this->work->begin()) {
            return $this->failed($batch, $startedAt, $forPerson, 'Another backup, restore or restore test is running now, so this backup was not made.', null, []);
        }
        $files = [];
        $stored = [];
        $destination = null;
        try {
            $destination = $this->destinations->current();
            $key = $this->keys->key();
            $pgDump = $this->tools->find('pg_dump');
            foreach ([$destination, $key, $pgDump] as $answer) {
                if ($answer instanceof Refusal) {
                    throw new BackupFailure($answer->message);
                }
            }
            /** @var ChosenDestination $destination */
            /** @var BackupKey $key */
            /** @var string $pgDump */
            $stamp = CarbonImmutable::instance($startedAt)->format('Ymd\THis\Z');
            $database = new EncryptedBackupWriter($files[] = $this->work->temporaryFile('backup', $batch, 'database'), $key, BackupKind::Database, $startedAt);
            $audit = new EncryptedBackupWriter($files[] = $this->work->temporaryFile('backup', $batch, 'auditTrail'), $key, BackupKind::AuditTrail, $startedAt);
            $kept = new EncryptedBackupWriter($files[] = $this->work->temporaryFile('backup', $batch, 'storedFiles'), $key, BackupKind::StoredFiles, $startedAt);
            try {
                $read = $this->readInOneSnapshot($pgDump, $database, $audit, $destination->name);
                $databaseFile = $database->finish();
                $auditFile = $audit->finish();
                $keptRead = $this->storedFiles->write($read['storedFiles'], static function (string $bytes) use ($kept): void {
                    $kept->write($bytes);
                });
                $keptFile = $kept->finish();
            } finally {
                $database->abandon();
                $audit->abandon();
                $kept->abandon();
            }
            $stored[] = $storedDatabase = $this->store($destination, new BackupObject("database-{$stamp}-{$batch}.mhbk", BackupKind::Database, $database->path(), $databaseFile['sizeBytes'], $databaseFile['sha256']), $batch);
            $stored[] = $storedAudit = $this->store($destination, new BackupObject("auditTrail-{$stamp}-{$batch}.mhbk", BackupKind::AuditTrail, $audit->path(), $auditFile['sizeBytes'], $auditFile['sha256']), $batch);
            $stored[] = $storedKept = $this->store($destination, new BackupObject("storedFiles-{$stamp}-{$batch}.mhbk", BackupKind::StoredFiles, $kept->path(), $keptFile['sizeBytes'], $keptFile['sha256']), $batch);
            $finishedAt = $this->now();
            $databaseRow = $this->succeeded($batch, BackupKind::Database, $startedAt, $finishedAt, $storedDatabase, $destination->name, $forPerson, $read['tableRows'], null, null,
                count($read['tableRows']).' tables, '.array_sum($read['tableRows']).' rows.');
            $this->succeeded($batch, BackupKind::AuditTrail, $startedAt, $finishedAt, $storedAudit, $destination->name, $forPerson, null, $read['audit']['lastSequence'], $read['audit']['lastFingerprint'],
                $read['audit']['entries'].' audit entries.');
            $this->succeeded($batch, BackupKind::StoredFiles, $startedAt, $finishedAt, $storedKept, $destination->name, $forPerson, null, null, null,
                $keptRead['files'].' stored files, '.$keptRead['bytes'].' bytes'.($keptRead['whole'] === $keptRead['files'] ? '.' : '; '.($keptRead['files'] - $keptRead['whole']).' of them could not be read whole and are not in it.'));
            $this->log->info('Backup made', ['batch' => $batch, 'destination' => $destination->name, 'sizeBytes' => $storedDatabase->sizeBytes, 'auditEntries' => $read['audit']['entries']]);
            $this->keepNewest($destination, $this->keepCount(), null);

            return $databaseRow;
        } catch (BackupFailure $failure) {
            return $this->failed($batch, $startedAt, $forPerson, $failure->getMessage(), $destination, $stored);
        } catch (\Throwable $unexpected) {
            return $this->failed($batch, $startedAt, $forPerson, 'The backup stopped on an unexpected '.$unexpected::class.'.', $destination, $stored, $unexpected);
        } finally {
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            $this->work->end();
        }
    }

    /**
     * Read the database and the audit trail in one snapshot: count each table's rows, check the trail
     * against its last good copy, write the copy of the trail, read which stored files the database
     * records, and dump the database with `pg_dump` in that snapshot.
     *
     * @param  string  $pgDump  The tool.
     * @param  EncryptedBackupWriter  $database  Where the dump goes.
     * @param  EncryptedBackupWriter  $audit  Where the copy of the trail goes.
     * @param  string  $destination  The destination, whose last good copy of the trail is compared.
     * @return array{tableRows: array<string, int>, audit: array{entries: int, lastSequence: int, lastFingerprint: ?string}, storedFiles: list<array{0: int, 1: StorageEntry}>}
     *
     * @throws BackupFailure When the connection is not PostgreSQL's, the trail no longer holds the last
     *                       entry of its last good copy, or a tool or a file fails.
     */
    private function readInOneSnapshot(string $pgDump, EncryptedBackupWriter $database, EncryptedBackupWriter $audit, string $destination): array
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof Connection || $connection->getDriverName() !== 'pgsql') {
            throw new BackupFailure('Backups are made of a PostgreSQL database.');
        }
        if ($connection->transactionLevel() > 0) {
            throw new BackupFailure('A backup reads its own snapshot, and is never made inside another transaction.');
        }
        $address = DatabaseAddress::of($connection);

        /** @var array{tableRows: array<string, int>, audit: array{entries: int, lastSequence: int, lastFingerprint: ?string}, storedFiles: list<array{0: int, 1: StorageEntry}>} */
        return $connection->transaction(function () use ($connection, $pgDump, $address, $database, $audit, $destination): array {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $exported = $connection->selectOne('SELECT pg_export_snapshot() AS snapshot');
            $snapshot = is_object($exported) && is_string($exported->snapshot ?? null) ? $exported->snapshot : throw new BackupFailure('The database gave no snapshot to dump.');
            $tableRows = TableCounts::of($connection);
            $lastCopy = $this->runs->lastGood(BackupKind::AuditTrail, $destination);
            $removed = $lastCopy?->auditLastSequence === null ? null : $this->auditCopies->checkAgainstTrail($lastCopy->auditLastSequence, $lastCopy->auditLastFingerprint, $connection);
            if ($removed !== null) {
                throw new BackupFailure($removed.' The last good copy of it is '.$lastCopy->name.'.');
            }
            $copied = $this->auditCopies->write($audit);
            $this->tools->dump($pgDump, $address, $snapshot, static function (string $bytes) use ($database): void {
                $database->write($bytes);
            });

            return ['tableRows' => $tableRows, 'audit' => $copied, 'storedFiles' => $this->storedFiles->recordsIn($connection)];
        });
    }

    /**
     * Hand one file to the destination. When it refuses, and it lists and removes, the older backups
     * beyond one fewer than the setting keeps are removed, the run's own spared, and it is offered once
     * more.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  BackupObject  $backup  The file.
     * @param  string  $batch  The run, whose files are never removed to make room.
     *
     * @throws BackupFailure When the destination refuses it, or holds something other than what was sent.
     */
    private function store(ChosenDestination $destination, BackupObject $backup, string $batch): StoredBackup
    {
        $stored = $destination->destination->store($backup);
        if ($stored instanceof Refusal && $destination->lists && $destination->removes) {
            $this->log->warning('The destination did not take a backup, so older ones are removed to make room and it is offered again', ['destination' => $destination->name, 'backup' => $backup->name, 'reason' => $stored->message]);
            $this->keepNewest($destination, max(1, $this->keepCount() - 1), $batch);
            $stored = $destination->destination->store($backup);
        }
        if ($stored instanceof Refusal) {
            throw new BackupFailure("The destination {$destination->name} did not take the backup: {$stored->message}");
        }
        if ($stored->sha256 !== $backup->sha256 || $stored->sizeBytes !== $backup->sizeBytes) {
            if ($destination->removes) {
                $destination->destination->remove($stored);
            }

            throw new BackupFailure("The destination {$destination->name} holds something other than the backup it was sent.");
        }

        return $stored;
    }

    /**
     * Remove what the destination holds beyond the newest of each kind it is to keep, when it lists and
     * removes. The files of a run that is spared are neither counted nor removed. A removal that fails is
     * logged and does not fail the backup.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  int  $keep  How many of each kind to keep, from 1 up.
     * @param  ?string  $spared  The run whose files are spared; none when null.
     */
    private function keepNewest(ChosenDestination $destination, int $keep, ?string $spared): void
    {
        if (! $destination->lists || ! $destination->removes) {
            return;
        }
        $held = $destination->destination->stored();
        if ($held instanceof Refusal) {
            $this->log->warning('The backups the destination holds could not be listed, so none was removed', ['destination' => $destination->name, 'reason' => $held->message]);

            return;
        }
        $seen = [];
        foreach ($held as $backup) {
            if ($spared !== null && str_contains($backup->name, '-'.$spared.'.')) {
                continue;
            }
            $seen[$backup->kind->value] = ($seen[$backup->kind->value] ?? 0) + 1;
            if ($seen[$backup->kind->value] <= $keep) {
                continue;
            }
            $removed = $destination->destination->remove($backup);
            if ($removed instanceof Refusal) {
                $this->log->warning('An old backup could not be removed', ['destination' => $destination->name, 'backup' => $backup->name, 'reason' => $removed->message]);
            }
        }
    }

    /**
     * How many backups of each kind the setting keeps, from 1 up.
     */
    private function keepCount(): int
    {
        return max(1, $this->settings->integer(BackupSettings::KEEP_COUNT));
    }

    /**
     * Record a file that was stored.
     *
     * @param  string  $batch  The run.
     * @param  BackupKind  $contents  What it holds.
     * @param  \DateTimeImmutable  $startedAt  When the run started.
     * @param  \DateTimeImmutable  $finishedAt  When it ended.
     * @param  StoredBackup  $stored  The file, as the destination holds it.
     * @param  string  $destination  The destination's name.
     * @param  ?PublicId  $forPerson  Who asked for it.
     * @param  ?array<string, int>  $tableRows  Each table's rows, for the database.
     * @param  ?int  $auditLastSequence  The copy's last place, for the audit trail.
     * @param  ?string  $auditLastFingerprint  The copy's last fingerprint, for the audit trail.
     * @param  string  $detail  What it holds, in words.
     */
    private function succeeded(string $batch, BackupKind $contents, \DateTimeImmutable $startedAt, \DateTimeImmutable $finishedAt, StoredBackup $stored, string $destination, ?PublicId $forPerson, ?array $tableRows, ?int $auditLastSequence, ?string $auditLastFingerprint, string $detail): BackupRunRecord
    {
        $record = new BackupRunRecord(
            batch: $batch,
            kind: BackupRunKind::Backup,
            contents: $contents,
            outcome: BackupOutcome::Succeeded,
            startedAt: $startedAt,
            finishedAt: $finishedAt,
            name: $stored->name,
            sizeBytes: $stored->sizeBytes,
            sha256: $stored->sha256,
            destination: $destination,
            location: $stored->location,
            storedAt: $stored->storedAt,
            tableRows: $tableRows,
            auditLastSequence: $auditLastSequence,
            auditLastFingerprint: $auditLastFingerprint,
            forPersonId: $forPerson?->value,
            detail: $detail,
        );
        $this->runs->record($record);

        return $record;
    }

    /**
     * Report and record a run that failed, after removing what it had stored. The report is logged first,
     * so a fault of the database itself still reaches the system faults queue; a row that cannot then be
     * written is logged too, and the record is still answered.
     *
     * @param  string  $batch  The run.
     * @param  \DateTimeImmutable  $startedAt  When it started.
     * @param  ?PublicId  $forPerson  Who asked for it.
     * @param  string  $reason  What went wrong, for an admin.
     * @param  ChosenDestination|Refusal|null  $destination  The destination, when one was found.
     * @param  list<StoredBackup>  $stored  What the run had stored there.
     * @param  ?\Throwable  $unexpected  What was thrown, when it was not a failure the backup describes.
     */
    private function failed(string $batch, \DateTimeImmutable $startedAt, ?PublicId $forPerson, string $reason, ChosenDestination|Refusal|null $destination, array $stored, ?\Throwable $unexpected = null): BackupRunRecord
    {
        $this->log->error('A backup failed', ['batch' => $batch, 'reason' => $reason, ...($unexpected === null ? [] : ['exception' => $unexpected])]);
        if ($destination instanceof ChosenDestination && $destination->removes) {
            foreach ($stored as $backup) {
                $removed = $destination->destination->remove($backup);
                if ($removed instanceof Refusal) {
                    $this->log->warning('A file of a failed backup could not be removed from the destination', ['destination' => $destination->name, 'backup' => $backup->name, 'reason' => $removed->message]);
                }
            }
        }
        $record = new BackupRunRecord(
            batch: $batch,
            kind: BackupRunKind::Backup,
            contents: BackupKind::Database,
            outcome: BackupOutcome::Failed,
            startedAt: $startedAt,
            finishedAt: $this->now(),
            destination: $destination instanceof ChosenDestination ? $destination->name : null,
            forPersonId: $forPerson?->value,
            detail: $reason,
        );
        try {
            $this->runs->record($record);
        } catch (\Throwable $notRecorded) {
            $this->log->error('A failed backup could not be recorded', ['batch' => $batch, 'exception' => $notRecorded]);
        }

        return $record;
    }

    /**
     * The time now, in UTC.
     */
    private function now(): \DateTimeImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->toDateTimeImmutable();
    }
}
