<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunKind;
use App\Enums\Integrations\BackupKind;
use App\Services\Files\StoredFilesBackup;
use App\Support\Backups\BackupFailure;
use App\Support\Backups\BackupKeys;
use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\ChosenDestination;
use App\Support\Backups\DatabaseAddress;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\Backups\PostgresTools;
use App\Support\Files\FileArchiveReader;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * A restore for real (docs/design.md OPS-35, R84): a backup of the database taken back from the
 * destination, decrypted with the backups' keys and restored into a named database, for the day a
 * backup is needed. It reads a backup exactly as the restore test does.
 *
 * The database is on the live database's server, reached with its account, and must exist and be empty:
 * the live database itself is refused, and so is one that holds any table, so a restore never mixes with
 * or overwrites what is there. What the backup holds and when it was made are read from its sealed header
 * and told before the restore starts. A restore holds the backup work's lock ({@see BackupWork}); each is
 * a row of `backup_runs`, and one that fails is also logged.
 *
 * The stored files made with a backup are put back by a second step, once the server runs on the
 * restored database ({@see restoreFiles()}): their records and their providers' records are that
 * database's, so only then is each file put back at the provider its record names. It puts back what the
 * provider does not hold, changes no record, and can be run again.
 */
final readonly class BackupRestorer
{
    /**
     * @param  BackupDestinations  $destinations  Where the backups are.
     * @param  BackupKeySource  $keys  The backups' keys.
     * @param  PostgresTools  $tools  `pg_restore`.
     * @param  BackupRuns  $runs  The record of runs.
     * @param  BackupLibrary  $library  Finds a backup and takes it back.
     * @param  BackupWork  $work  One piece of backup work at a time.
     * @param  DatabaseManager  $databases  The connections, the target's among them while it is checked.
     * @param  Repository  $config  Where the target's connection settings are put.
     * @param  PublicIdGenerator  $ids  The run's batch.
     * @param  ClockInterface  $clock  When.
     * @param  LoggerInterface  $log  The log.
     * @param  StoredFilesBackup  $storedFiles  Puts the stored files back.
     */
    public function __construct(
        private BackupDestinations $destinations,
        private BackupKeySource $keys,
        private PostgresTools $tools,
        private BackupRuns $runs,
        private BackupLibrary $library,
        private BackupWork $work,
        private DatabaseManager $databases,
        private Repository $config,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private StoredFilesBackup $storedFiles,
    ) {}

    /**
     * Restore a backup into a named empty database.
     *
     * @param  string  $name  The backup, by its name.
     * @param  string  $into  The database to restore into.
     * @param  ?PublicId  $forPerson  The person it is made for.
     * @param  \Closure(EncryptedBackupReader, StoredBackup): void  $starting  Told what the backup is, from its
     *                                                                         sealed header, before the restore starts.
     * @return BackupRunRecord The run's row, as recorded: its outcome says whether it was restored.
     */
    public function restore(string $name, string $into, ?PublicId $forPerson, \Closure $starting): BackupRunRecord
    {
        $batch = $this->ids->next()->value;
        $startedAt = $this->now();
        if (! $this->work->begin()) {
            return $this->record($batch, $startedAt, $forPerson, null, null, BackupOutcome::Failed, 'Another backup, restore or restore test is running now, so nothing was restored.');
        }
        $file = $this->work->temporaryFile('restore', $batch, 'database');
        $chosen = null;
        $backup = null;
        try {
            $destination = $this->destinations->current();
            $keys = $this->keys->keys();
            $pgRestore = $this->tools->find('pg_restore');
            foreach ([$destination, $keys, $pgRestore] as $answer) {
                if ($answer instanceof Refusal) {
                    throw new BackupFailure($answer->message);
                }
            }
            /** @var ChosenDestination $destination */
            /** @var BackupKeys $keys */
            /** @var string $pgRestore */
            $chosen = $destination;
            $server = $this->databases->connection();
            if ($server->getDriverName() !== 'pgsql') {
                throw new BackupFailure('A backup is restored on a PostgreSQL server.');
            }
            $this->refuseTarget($server, $into);
            [$backup, $record] = $this->library->find($destination, $name, BackupKind::Database);
            $this->library->takeBack($destination, $backup, $record, $file);
            $reader = new EncryptedBackupReader($file, $keys, BackupKind::Database);
            try {
                $starting($reader, $backup);
                $this->tools->restore($pgRestore, DatabaseAddress::of($server)->withDatabase($into), static fn (): ?string => $reader->next());
            } finally {
                $reader->close();
            }
            $madeAt = CarbonImmutable::instance($reader->madeAt)->format('Y-m-d H:i:s');
        } catch (BackupFailure $failure) {
            return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Failed, $failure->getMessage());
        } catch (\Throwable $unexpected) {
            return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Failed, 'The restore stopped on an unexpected '.$unexpected::class.'.', $unexpected);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            $this->work->end();
        }

        return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Succeeded, "The backup of the database made at {$madeAt} UTC was restored into {$into}.");
    }

    /**
     * Put back the stored files made with a backup of the database, at the providers the live database's
     * records name, once the server runs on the database that backup was restored into: every file the
     * live database records and its provider does not hold. Then every record is asked of its provider,
     * and the run fails while one is not held.
     *
     * @param  string  $name  The backup of the database, by its name, or the stored files' own.
     * @param  ?PublicId  $forPerson  The person it is made for.
     * @param  \Closure(EncryptedBackupReader, StoredBackup): void  $starting  Told what the backup is, from its
     *                                                                         sealed header, before anything is put back.
     * @return BackupRunRecord The run's row, as recorded: its outcome says whether every record's file is held.
     */
    public function restoreFiles(string $name, ?PublicId $forPerson, \Closure $starting): BackupRunRecord
    {
        $batch = $this->ids->next()->value;
        $startedAt = $this->now();
        if (! $this->work->begin()) {
            return $this->record($batch, $startedAt, $forPerson, null, null, BackupOutcome::Failed, 'Another backup, restore or restore test is running now, so nothing was put back.', null, BackupKind::StoredFiles);
        }
        $file = $this->work->temporaryFile('restore', $batch, 'storedFiles');
        $chosen = null;
        $backup = null;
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
            $chosen = $destination;
            [$named, $record] = $this->library->find($destination, $name, null);
            $made = $named->kind === BackupKind::StoredFiles ? [$named, $record] : $this->library->madeWith($destination, $named, $record, BackupKind::StoredFiles);
            if ($made === null) {
                throw new BackupFailure("No backup of the stored files was made with {$name}, so none can be put back from it.");
            }
            [$backup, $keptRecord] = $made;
            $this->library->takeBack($destination, $backup, $keptRecord, $file);
            $reader = new EncryptedBackupReader($file, $keys, BackupKind::StoredFiles);
            try {
                $starting($reader, $backup);
                $put = $this->storedFiles->restore(new FileArchiveReader(static fn (): ?string => $reader->next()));
            } catch (\UnexpectedValueException $unreadable) {
                throw new BackupFailure($unreadable->getMessage());
            } finally {
                $reader->close();
            }
        } catch (BackupFailure $failure) {
            return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Failed, $failure->getMessage(), null, BackupKind::StoredFiles);
        } catch (\Throwable $unexpected) {
            return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Failed, 'Putting the stored files back stopped on an unexpected '.$unexpected::class.'.', $unexpected, BackupKind::StoredFiles);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            $this->work->end();
        }
        $detail = "{$put['restored']} stored files were put back, {$put['held']} were held already, {$put['unrecorded']} the database no longer records were left, and {$put['notRead']} were not in the backup.";
        if ($put['problems'] !== [] || $put['missing'] !== []) {
            $missing = $put['missing'] === [] ? '' : ' '.count($put['missing']).' files the database records are not held by their provider: '.implode(', ', array_slice($put['missing'], 0, 5)).'.';

            return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Failed, $detail.$missing.($put['problems'] === [] ? '' : ' '.implode(' ', $put['problems'])), null, BackupKind::StoredFiles);
        }

        return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Succeeded, $detail.' Every file the database records is held by its provider.', null, BackupKind::StoredFiles);
    }

    /**
     * Refuse a database to restore into that is the live one, does not exist, or is not empty.
     *
     * @param  Connection  $server  The live database's connection.
     * @param  string  $into  The database named.
     *
     * @throws BackupFailure When it is refused.
     */
    private function refuseTarget(Connection $server, string $into): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $into) !== 1) {
            throw new BackupFailure('A database to restore into is named with letters, digits and underscores, up to 63 of them.');
        }
        if ($into === $server->getDatabaseName()) {
            throw new BackupFailure("The database {$into} is the live database, and a backup is never restored over it. Restore into a new empty database, then move the server to it.");
        }
        if ($server->selectOne('SELECT 1 AS found FROM pg_database WHERE datname = ?', [$into]) === null) {
            throw new BackupFailure("There is no database {$into} on the database server. Make it, empty, first.");
        }
        $connectionName = 'restoreInto_'.$into;
        $this->config->set("database.connections.{$connectionName}", [...$server->getConfig(), 'name' => $connectionName, 'database' => $into]);
        try {
            $held = $this->databases->connection($connectionName)->selectOne(
                "SELECT count(*) AS relations FROM pg_class JOIN pg_namespace ON pg_namespace.oid = pg_class.relnamespace
                 WHERE pg_namespace.nspname NOT IN ('pg_catalog', 'information_schema') AND pg_namespace.nspname NOT LIKE 'pg\\_toast%' AND pg_namespace.nspname NOT LIKE 'pg\\_temp%'",
            );
        } finally {
            $this->databases->purge($connectionName);
            $this->config->set("database.connections.{$connectionName}", null);
        }
        if (! is_object($held) || ! is_numeric($held->relations ?? null) || (int) $held->relations > 0) {
            throw new BackupFailure("The database {$into} is not empty, and a backup is restored only into an empty one.");
        }
    }

    /**
     * Record the run, and log it.
     *
     * @param  string  $batch  The run.
     * @param  \DateTimeImmutable  $startedAt  When it started.
     * @param  ?PublicId  $forPerson  Who asked for it.
     * @param  ?ChosenDestination  $destination  The destination, when one was found.
     * @param  ?StoredBackup  $backup  The backup, when one was found.
     * @param  BackupOutcome  $outcome  How it ended.
     * @param  string  $detail  What was done, or what went wrong.
     * @param  ?\Throwable  $unexpected  What was thrown, when it was not a failure the restore describes.
     * @param  BackupKind  $contents  What was restored.
     */
    private function record(string $batch, \DateTimeImmutable $startedAt, ?PublicId $forPerson, ?ChosenDestination $destination, ?StoredBackup $backup, BackupOutcome $outcome, string $detail, ?\Throwable $unexpected = null, BackupKind $contents = BackupKind::Database): BackupRunRecord
    {
        $record = new BackupRunRecord(
            batch: $batch,
            kind: BackupRunKind::Restore,
            contents: $contents,
            outcome: $outcome,
            startedAt: $startedAt,
            finishedAt: $this->now(),
            name: $backup?->name,
            sizeBytes: $backup?->sizeBytes,
            sha256: $backup?->sha256,
            destination: $destination?->name,
            location: $backup?->location,
            storedAt: $backup?->storedAt,
            forPersonId: $forPerson?->value,
            detail: $detail,
        );
        if ($outcome === BackupOutcome::Failed) {
            $this->log->warning('A restore failed', ['batch' => $batch, 'backup' => $backup?->name, 'reason' => $detail, ...($unexpected === null ? [] : ['exception' => $unexpected])]);
        } else {
            $this->log->info('A backup was restored', ['batch' => $batch, 'backup' => $backup?->name]);
        }
        try {
            $this->runs->record($record);
        } catch (\Throwable $notRecorded) {
            $this->log->error('A restore could not be recorded', ['batch' => $batch, 'exception' => $notRecorded]);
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
