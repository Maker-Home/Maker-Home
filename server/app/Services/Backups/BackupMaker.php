<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\StoredBackup;
use App\Contracts\SettingsReader;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunKind;
use App\Enums\Integrations\BackupKind;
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
 * in its custom format, and the copy of the audit trail, each encrypted as a stream with the backups'
 * own key and handed to the destination.
 *
 * Both are read in one snapshot of the database, which a read-only transaction exports for `pg_dump`,
 * and in the same snapshot each table's rows are counted, for the restore test to compare. The dump goes
 * from `pg_dump`'s output straight into the encrypting writer, so the only file it makes is encrypted,
 * in the temporary folder, and is removed once the destination has its copy, whatever happens.
 *
 * Each run is two rows of `backup_runs`, one a file, sharing the run's batch; a run that fails before it
 * has files is one row for the database. A failure is recorded and logged at error, which is how it
 * reaches the system faults queue (LOG-4, QUE-3). After a run that succeeded, the destination keeps the
 * newest of each kind as the setting says, when it declares that it lists and removes; which to keep is
 * the core's decision, never the destination's.
 */
final readonly class BackupMaker
{
    /**
     * @param  BackupDestinations  $destinations  Where backups go.
     * @param  BackupKeySource  $keys  The backups' key.
     * @param  PostgresTools  $tools  `pg_dump`.
     * @param  AuditTrailCopies  $auditCopies  Writes the copy of the audit trail.
     * @param  BackupRuns  $runs  The record of runs.
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  PublicIdGenerator  $ids  The run's batch.
     * @param  SettingsReader  $settings  How many backups are kept.
     * @param  ClockInterface  $clock  When.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private BackupDestinations $destinations,
        private BackupKeySource $keys,
        private PostgresTools $tools,
        private AuditTrailCopies $auditCopies,
        private BackupRuns $runs,
        private ConnectionResolverInterface $connections,
        private PublicIdGenerator $ids,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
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
        $files = [];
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
            $database = new EncryptedBackupWriter($files[] = $this->temporaryFile($batch, 'database'), $key);
            $audit = new EncryptedBackupWriter($files[] = $this->temporaryFile($batch, 'auditTrail'), $key);
            try {
                $read = $this->readInOneSnapshot($pgDump, $database, $audit);
                $databaseFile = $database->finish();
                $auditFile = $audit->finish();
            } finally {
                $database->abandon();
                $audit->abandon();
            }
            $storedDatabase = $this->store($destination, new BackupObject("database-{$stamp}-{$batch}.mhbk", BackupKind::Database, $database->path(), $databaseFile['sizeBytes'], $databaseFile['sha256']));
            $storedAudit = $this->store($destination, new BackupObject("auditTrail-{$stamp}-{$batch}.mhbk", BackupKind::AuditTrail, $audit->path(), $auditFile['sizeBytes'], $auditFile['sha256']));
        } catch (BackupFailure $failure) {
            return $this->failed($batch, $startedAt, $forPerson, $failure->getMessage(), $destination);
        } catch (\Throwable $unexpected) {
            return $this->failed($batch, $startedAt, $forPerson, 'The backup stopped on an unexpected '.$unexpected::class.'.', $destination, $unexpected);
        } finally {
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        $finishedAt = $this->now();
        $databaseRow = $this->succeeded($batch, BackupKind::Database, $startedAt, $finishedAt, $storedDatabase, $destination->name, $forPerson, $read['tableRows'], null, null,
            count($read['tableRows']).' tables, '.array_sum($read['tableRows']).' rows.');
        $this->succeeded($batch, BackupKind::AuditTrail, $startedAt, $finishedAt, $storedAudit, $destination->name, $forPerson, null, $read['audit']['lastSequence'], $read['audit']['lastFingerprint'],
            $read['audit']['entries'].' audit entries.');
        $this->log->info('Backup made', ['batch' => $batch, 'destination' => $destination->name, 'sizeBytes' => $storedDatabase->sizeBytes, 'auditEntries' => $read['audit']['entries']]);
        $this->keepNewest($destination);

        return $databaseRow;
    }

    /**
     * Read the database and the audit trail in one snapshot: count each table's rows, write the copy of
     * the trail, and dump the database with `pg_dump` in that snapshot.
     *
     * @param  string  $pgDump  The tool.
     * @param  EncryptedBackupWriter  $database  Where the dump goes.
     * @param  EncryptedBackupWriter  $audit  Where the copy of the trail goes.
     * @return array{tableRows: array<string, int>, audit: array{entries: int, lastSequence: int, lastFingerprint: ?string}}
     *
     * @throws BackupFailure When the connection is not PostgreSQL's, or a tool or a file fails.
     */
    private function readInOneSnapshot(string $pgDump, EncryptedBackupWriter $database, EncryptedBackupWriter $audit): array
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof Connection || $connection->getDriverName() !== 'pgsql') {
            throw new BackupFailure('Backups are made of a PostgreSQL database.');
        }
        if ($connection->transactionLevel() > 0) {
            throw new BackupFailure('A backup reads its own snapshot, and is never made inside another transaction.');
        }
        $address = DatabaseAddress::of($connection);

        /** @var array{tableRows: array<string, int>, audit: array{entries: int, lastSequence: int, lastFingerprint: ?string}} */
        return $connection->transaction(function () use ($connection, $pgDump, $address, $database, $audit): array {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $exported = $connection->selectOne('SELECT pg_export_snapshot() AS snapshot');
            $snapshot = is_object($exported) && is_string($exported->snapshot ?? null) ? $exported->snapshot : throw new BackupFailure('The database gave no snapshot to dump.');
            $tableRows = TableCounts::of($connection);
            $copied = $this->auditCopies->write($audit);
            $this->tools->dump($pgDump, $address, $snapshot, static function (string $bytes) use ($database): void {
                $database->write($bytes);
            });

            return ['tableRows' => $tableRows, 'audit' => $copied];
        });
    }

    /**
     * Hand one file to the destination.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  BackupObject  $backup  The file.
     *
     * @throws BackupFailure When the destination refuses it, or holds something other than what was sent.
     */
    private function store(ChosenDestination $destination, BackupObject $backup): StoredBackup
    {
        $stored = $destination->destination->store($backup);
        if ($stored instanceof Refusal) {
            throw new BackupFailure("The destination {$destination->name} did not take the backup: {$stored->message}");
        }
        if ($stored->sha256 !== $backup->sha256 || $stored->sizeBytes !== $backup->sizeBytes) {
            throw new BackupFailure("The destination {$destination->name} holds something other than the backup it was sent.");
        }

        return $stored;
    }

    /**
     * Remove what the destination holds beyond the newest of each kind the setting keeps, when it lists
     * and removes. A removal that fails is logged and does not fail the backup, which is safely stored.
     *
     * @param  ChosenDestination  $destination  The destination.
     */
    private function keepNewest(ChosenDestination $destination): void
    {
        if (! $destination->lists || ! $destination->removes) {
            return;
        }
        $keep = max(1, $this->settings->integer(BackupSettings::KEEP_COUNT));
        $held = $destination->destination->stored();
        if ($held instanceof Refusal) {
            $this->log->warning('The backups the destination holds could not be listed, so none was removed', ['destination' => $destination->name, 'reason' => $held->message]);

            return;
        }
        $seen = [];
        foreach ($held as $backup) {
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
     * Record and report a run that failed.
     *
     * @param  string  $batch  The run.
     * @param  \DateTimeImmutable  $startedAt  When it started.
     * @param  ?PublicId  $forPerson  Who asked for it.
     * @param  string  $reason  What went wrong, for an admin.
     * @param  ChosenDestination|Refusal|null  $destination  The destination, when one was found.
     * @param  ?\Throwable  $unexpected  What was thrown, when it was not a failure the backup describes.
     */
    private function failed(string $batch, \DateTimeImmutable $startedAt, ?PublicId $forPerson, string $reason, ChosenDestination|Refusal|null $destination, ?\Throwable $unexpected = null): BackupRunRecord
    {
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
        $this->runs->record($record);
        $this->log->error('A backup failed', ['batch' => $batch, 'reason' => $reason, ...($unexpected === null ? [] : ['exception' => $unexpected])]);

        return $record;
    }

    /**
     * A file in the temporary folder for one of the run's backups, not made yet.
     *
     * @param  string  $batch  The run.
     * @param  string  $kind  What it will hold.
     */
    private function temporaryFile(string $batch, string $kind): string
    {
        return sys_get_temp_dir().'/backup-'.$batch.'-'.$kind.'.mhbk';
    }

    /**
     * The time now, in UTC.
     */
    private function now(): \DateTimeImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->toDateTimeImmutable();
    }
}
