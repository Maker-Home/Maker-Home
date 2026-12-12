<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunType;
use App\Enums\Integrations\BackupType;
use App\Services\Files\StoredFilesBackup;
use App\Support\Backups\BackupFailure;
use App\Support\Backups\BackupKeys;
use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\ChosenDestination;
use App\Support\Backups\DatabaseAddress;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\Backups\PostgresTools;
use App\Support\Files\FileArchiveReader;
use App\Support\Files\RecordedFile;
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
 * restored database ({@see restoreFiles()}): their records and their plugins' records are that
 * database's, so only then is each file put back at the plugin its record names. A restore therefore
 * writes its own row into the database it restored into, under the batch of the run that made the
 * backup, and putting the files back is refused on a database that neither made the backup nor holds
 * that row, which is a server not yet moved to the restored database, and on a database that lacks a
 * migration this code has, before a row of it is read ({@see EarlierVersion}). It puts back every whole file the
 * plugin does not hold whole, changes no record, can be run again, and holds every record's file to its
 * size and SHA-256 at the end.
 */
final readonly class BackupRestorer
{
    /** The most files a run's row names. */
    private const int NAMED = 5;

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
     * @param  TemporaryRoom  $room  Whether the temporary folder has room for their archive.
     * @param  EarlierVersion  $earlier  Whether the database the server runs on lacks a migration of this code.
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
        private TemporaryRoom $room,
        private EarlierVersion $earlier,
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
            foreach ([$destination, $keys, $pgRestore] as $result) {
                if ($result instanceof Refusal) {
                    throw new BackupFailure($result->message);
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
            [$backup, $record] = $this->library->find($destination, $name, BackupType::Database);
            $this->library->takeBack($destination, $backup, $record, $file);
            $reader = new EncryptedBackupReader($file, $keys, BackupType::Database);
            try {
                $starting($reader, $backup);
                $this->tools->restore($pgRestore, DatabaseAddress::of($server)->withDatabase($into), static fn (): ?string => $reader->next());
            } finally {
                $reader->close();
            }
            $madeAt = CarbonImmutable::instance($reader->madeAt)->format('Y-m-d H:i:s');
            $this->markRestored($server, $into, $backup, $record, $startedAt, $forPerson, "The backup of the database created at {$madeAt} UTC was restored into this database.");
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

        return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Succeeded, "The backup of the database created at {$madeAt} UTC was restored into {$into}.");
    }

    /**
     * Put back the stored files made with a backup of the database, at the plugins the live database's
     * records name, once the server runs on the database that backup was restored into: every file the
     * live database records and its plugin does not hold. Then every record is asked of its plugin,
     * and the run fails while one is not held.
     *
     * @param  string  $name  The backup of the database, by its name, or the stored files' own.
     * @param  ?PublicId  $forPerson  The person it is made for.
     * @param  \Closure(EncryptedBackupReader, StoredBackup): void  $starting  Told what the backup is, from its
     *                                                                         sealed header, before anything is put back.
     * @param  ?\Closure(RecordedFile): void  $notHeld  Told each record whose file its plugin still does not
     *                                                  hold whole, the newest first; the run's row names only
     *                                                  the first few.
     * @return BackupRunRecord The run's row, as recorded: its outcome says whether every record's file is held.
     */
    public function restoreFiles(string $name, ?PublicId $forPerson, \Closure $starting, ?\Closure $notHeld = null): BackupRunRecord
    {
        $batch = $this->ids->next()->value;
        $startedAt = $this->now();
        if (! $this->work->begin()) {
            return $this->record($batch, $startedAt, $forPerson, null, null, BackupOutcome::Failed, 'Another backup, restore or restore test is running now, so nothing was put back.', null, BackupType::StoredFiles);
        }
        $file = $this->work->temporaryFile('restore', $batch, 'storedFiles');
        $chosen = null;
        $backup = null;
        try {
            $lacking = $this->earlier->lacking($this->databases->connection());
            if ($lacking !== []) {
                throw new BackupFailure('The database the server runs on lacks '.count($lacking).' of the migrations this version of the code has, the first of them '.$lacking[0].', so this version does not read its records and nothing was put back. A backup created by an earlier version is restored, and its stored files put back, with that version.');
            }
            $destination = $this->destinations->current();
            $keys = $this->keys->keys();
            foreach ([$destination, $keys] as $result) {
                if ($result instanceof Refusal) {
                    throw new BackupFailure($result->message);
                }
            }
            /** @var ChosenDestination $destination */
            /** @var BackupKeys $keys */
            $chosen = $destination;
            [$named, $record] = $this->library->find($destination, $name, null);
            $made = $named->type === BackupType::StoredFiles ? [$named, $record] : $this->library->madeWith($destination, $named, $record, BackupType::StoredFiles);
            if ($made === null) {
                throw new BackupFailure("No backup of the stored files was created with {$name}, so none can be put back from it.");
            }
            [$backup, $keptRecord] = $made;
            $madeIn = $keptRecord->batch ?? BackupLibrary::batchOf($backup->name);
            if ($madeIn === null || ! $this->runs->knows($madeIn)) {
                throw new BackupFailure("The database the server runs on was neither restored from the backup {$name} nor created it, so its records are not that backup's and nothing was put back. Move the server to the database the backup was restored into, then run this again.");
            }
            $noRoom = $this->room->shortfall($backup->sizeBytes, 'the stored files');
            if ($noRoom !== null) {
                throw new BackupFailure($noRoom);
            }
            $this->library->takeBack($destination, $backup, $keptRecord, $file);
            $reader = new EncryptedBackupReader($file, $keys, BackupType::StoredFiles);
            try {
                $starting($reader, $backup);
                $put = $this->storedFiles->restore(new FileArchiveReader(static fn (): ?string => $reader->next()));
            } catch (\UnexpectedValueException $unreadable) {
                throw new BackupFailure($unreadable->getMessage());
            } finally {
                $reader->close();
            }
        } catch (BackupFailure $failure) {
            return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Failed, $failure->getMessage(), null, BackupType::StoredFiles);
        } catch (\Throwable $unexpected) {
            return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Failed, 'Putting the stored files back stopped on an unexpected '.$unexpected::class.'.', $unexpected, BackupType::StoredFiles);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            $this->work->end();
        }
        $detail = "{$put['restored']} stored files were put back, {$put['held']} were held whole already, {$put['unrecorded']} the database no longer records were left, and {$put['notWhole']} were not in the backup whole.";
        if ($put['problems'] !== [] || $put['missing'] !== []) {
            foreach ($put['missing'] as $missing) {
                if ($notHeld !== null) {
                    $notHeld($missing);
                }
            }
            $named = array_map(static fn (RecordedFile $record): string => $record->named(), array_slice($put['missing'], 0, self::NAMED));
            $more = count($put['missing']) - self::NAMED;
            $missing = $put['missing'] === [] ? '' : ' '.count($put['missing']).' files the database records are not held whole by their plugin: '.implode(', ', $named).($more > 0 ? " and {$more} more" : '').'.';
            $problems = array_slice($put['problems'], 0, self::NAMED);

            return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Failed, $detail.$missing.($problems === [] ? '' : ' '.implode(' ', $problems)), null, BackupType::StoredFiles);
        }

        return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Succeeded, $detail.' Every file the database records is held whole by its plugin.', null, BackupType::StoredFiles);
    }

    /**
     * Write into the database a backup was just restored into the row that says so, under the batch of
     * the run that made the backup, so that once the server runs on it {@see restoreFiles()} knows its
     * records are that backup's. The restored rows of `backup_runs` are those of the backup's snapshot,
     * which was taken before its own run was recorded.
     *
     * @param  Connection  $server  The live database's connection.
     * @param  string  $into  The database restored into.
     * @param  StoredBackup  $backup  The backup restored.
     * @param  ?BackupRunRecord  $record  Its row, when this server made it.
     * @param  \DateTimeImmutable  $startedAt  When the restore started.
     * @param  ?PublicId  $forPerson  Who asked for it.
     * @param  string  $detail  What was done.
     *
     * @throws BackupFailure When the backup's name says no run, or the row cannot be written.
     */
    private function markRestored(Connection $server, string $into, StoredBackup $backup, ?BackupRunRecord $record, \DateTimeImmutable $startedAt, ?PublicId $forPerson, string $detail): void
    {
        $batch = $record->batch ?? BackupLibrary::batchOf($backup->name) ?? throw new BackupFailure("The backup {$backup->name} was restored into {$into}, and its name says no run, so the database cannot be marked as restored from it and its stored files cannot be put back.");
        $connectionName = 'restoredInto_'.$into;
        $this->config->set("database.connections.{$connectionName}", [...$server->getConfig(), 'name' => $connectionName, 'database' => $into]);
        try {
            $this->runs->record(new BackupRunRecord(
                batch: $batch,
                type: BackupRunType::Restore,
                contents: BackupType::Database,
                outcome: BackupOutcome::Succeeded,
                startedAt: $startedAt,
                finishedAt: $this->now(),
                name: $backup->name,
                sizeBytes: $backup->sizeBytes,
                sha256: $backup->sha256,
                location: $backup->location,
                storedAt: $backup->storedAt,
                forPersonId: $forPerson?->value,
                detail: $detail,
            ), $connectionName);
        } catch (\Throwable $notWritten) {
            throw new BackupFailure("The backup {$backup->name} was restored into {$into}, and the row that marks it as restored from that backup could not be written there, so its stored files cannot be put back: restore it again into a new empty database.", 0, $notWritten);
        } finally {
            $this->databases->purge($connectionName);
            $this->config->set("database.connections.{$connectionName}", null);
        }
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
            throw new BackupFailure("There is no database {$into} on the database server. Create it, empty, first.");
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
     * @param  BackupType  $contents  What was restored.
     */
    private function record(string $batch, \DateTimeImmutable $startedAt, ?PublicId $forPerson, ?ChosenDestination $destination, ?StoredBackup $backup, BackupOutcome $outcome, string $detail, ?\Throwable $unexpected = null, BackupType $contents = BackupType::Database): BackupRunRecord
    {
        $record = new BackupRunRecord(
            batch: $batch,
            type: BackupRunType::Restore,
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
