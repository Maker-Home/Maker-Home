<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\Capabilities\StoredBackup;
use App\Contracts\DatabaseHostDisk;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunType;
use App\Enums\Integrations\BackupType;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditChainWriter;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WriteGuard;
use App\Services\Database\DiskGuard;
use App\Services\Files\StoredFilesBackup;
use App\Support\Backups\BackupFailure;
use App\Support\Backups\BackupKeys;
use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\ChosenDestination;
use App\Support\Backups\DatabaseAddress;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\Backups\PostgresTools;
use App\Support\Backups\RestoreKeys;
use App\Support\Backups\TableCounts;
use App\Support\Database\ByteSize;
use App\Support\Files\FileArchiveReader;
use App\Support\Files\RecordedFile;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use App\Support\Settings\SettingValues;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The tested restore (docs/design.md OPS-35, OPS-30, AUD-6): a backup taken back from the destination,
 * decrypted with the backups' key, restored into a scratch database and checked there.
 *
 * The backup is the newest good one of the database sent to the destination, or the one named. Its file
 * must match the SHA-256 recorded when it was made (or, for one this server has no row of, the one the
 * destination lists), its sealed header must say it holds the database, and it is decrypted as a stream
 * straight into `pg_restore`. In the scratch database the migrations must be there, every one this code has
 * among them, or the test stops before it reads a row and says that the backup was made by an earlier
 * version, which restores and tests it ({@see EarlierVersion}); every table must hold
 * the rows it held in the backup's own snapshot, the audit trail's chain must verify and end where the
 * copy of the trail made with the backup ends, and one value the keyring encrypted must open with the
 * master key. The stored files made with the backup are taken back too and read through: they must hold,
 * whole, the bytes of every file the restored database records, and the test fails naming each one they do
 * not ({@see StoredFilesBackup}).
 * Then every copy of the audit trail the destination still keeps is taken back and read
 * through, and the server's trail must still hold the last entry of each, so entries removed from the end
 * of the trail show for as long as a copy made before the removal is kept.
 *
 * The keys are the server's own, from its environment, or ones given by hand for the test, so the sealed
 * copies kept off the premises are proven too (OPS-30); the detail says which keys were proven.
 *
 * A test holds the backup work's lock ({@see BackupWork}) for its whole length, and one that finds it taken
 * is recorded as failed and does nothing. The scratch database has one name for each live database, so a
 * test first drops whatever a killed test left under it; it is made only when the database host has room
 * for a copy of the live database above the disk guard's margin, and is dropped again whatever happens,
 * and so are the files taken back into the temporary folder. Each test is a row of `backup_runs`; one that
 * fails is also logged at error, which reaches the system faults queue.
 */
final readonly class RestoreTester
{
    /** The prefix of the scratch database's name. */
    public const string SCRATCH_PREFIX = 'mh_restoretest_';

    /**
     * @param  BackupDestinations  $destinations  Where the backups are.
     * @param  BackupKeySource  $keys  The backups' keys from the environment.
     * @param  Keyring  $keyring  The master keys from the environment.
     * @param  PostgresTools  $tools  `pg_restore`.
     * @param  BackupRuns  $runs  The record of runs.
     * @param  BackupLibrary  $library  Finds a backup and takes it back.
     * @param  BackupWork  $work  One piece of backup work at a time.
     * @param  AuditTrailCopies  $auditCopies  Reads a copy of the audit trail.
     * @param  AuditChainVerifier  $chain  Walks a trail's chain.
     * @param  DatabaseHostDisk  $disk  The database host's free disk.
     * @param  DiskGuard  $diskGuard  The standing margin of that disk.
     * @param  DatabaseManager  $databases  The connections, the scratch one among them while it exists.
     * @param  Repository  $config  Where the scratch connection's settings are put.
     * @param  MigrationWindow  $migrations  Lets the schema statements through: making and dropping the
     *                                       scratch database.
     * @param  PublicIdGenerator  $ids  The test's batch.
     * @param  ClockInterface  $clock  When.
     * @param  LoggerInterface  $log  The log.
     * @param  StoredFilesBackup  $storedFiles  Reads the stored files of a backup.
     * @param  TemporaryRoom  $room  Whether the temporary folder has room for their archive.
     * @param  EarlierVersion  $earlier  Whether the restored database was made by an earlier version.
     */
    public function __construct(
        private BackupDestinations $destinations,
        private BackupKeySource $keys,
        private Keyring $keyring,
        private PostgresTools $tools,
        private BackupRuns $runs,
        private BackupLibrary $library,
        private BackupWork $work,
        private AuditTrailCopies $auditCopies,
        private AuditChainVerifier $chain,
        private DatabaseHostDisk $disk,
        private DiskGuard $diskGuard,
        private DatabaseManager $databases,
        private Repository $config,
        private MigrationWindow $migrations,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private StoredFilesBackup $storedFiles,
        private TemporaryRoom $room,
        private EarlierVersion $earlier,
    ) {}

    /**
     * The name of the scratch database a test of one live database uses.
     *
     * @param  string  $liveDatabase  The live database's name.
     */
    public static function scratchNameFor(string $liveDatabase): string
    {
        return self::SCRATCH_PREFIX.substr(hash('sha256', $liveDatabase), 0, 24);
    }

    /**
     * Test a restore now.
     *
     * @param  ?string  $name  The backup to restore; the newest good one when null.
     * @param  ?PublicId  $forPerson  The person it is made for, when a person asked for it.
     * @param  ?RestoreKeys  $given  Keys given by hand for this test, in place of the environment's.
     * @return BackupRunRecord The test's row, as recorded: its outcome says whether the restore held.
     */
    public function test(?string $name = null, ?PublicId $forPerson = null, ?RestoreKeys $given = null): BackupRunRecord
    {
        $batch = $this->ids->next()->value;
        $startedAt = $this->now();
        if (! $this->work->begin()) {
            return $this->record($batch, $startedAt, $forPerson, null, null, BackupOutcome::Failed, 'Another backup, restore or restore test is running now, so this test was not run.');
        }
        $files = [];
        $chosen = null;
        $backup = null;
        try {
            $destination = $this->destinations->current();
            $keys = $given->backup ?? $this->keys->keys();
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
            [$backup, $record] = $this->library->find($destination, $name, BackupType::Database);
            $file = $files[] = $this->work->temporaryFile('restoreTest', $batch, 'database');
            $this->library->takeBack($destination, $backup, $record, $file);
            $masterKeys = $given->master ?? $this->keyring;
            [$found, $recorded] = $this->restoreAndCheck($file, $keys, $pgRestore, $record, $masterKeys, $given?->master !== null, $given?->backup !== null);
            $found[] = $this->checkStoredFiles($destination, $keys, $backup, $record, $recorded, $batch, $files);
            $found[] = $this->checkAuditCopies($destination, $keys, $batch, $files);
        } catch (BackupFailure $failure) {
            return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Failed, $failure->getMessage());
        } catch (\Throwable $unexpected) {
            return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Failed, 'The restore test stopped on an unexpected '.$unexpected::class.'.', $unexpected);
        } finally {
            foreach ($files as $taken) {
                if (is_file($taken)) {
                    unlink($taken);
                }
            }
            $this->work->end();
        }

        return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Succeeded, implode(' ', $found));
    }

    /**
     * Restore the dump into the scratch database, check it there, read which stored files it records, and
     * drop the database.
     *
     * @param  string  $file  The encrypted dump.
     * @param  BackupKeys  $keys  The backups' keys.
     * @param  string  $pgRestore  The tool.
     * @param  ?BackupRunRecord  $record  The backup's row, with the counts of its snapshot.
     * @param  Keyring  $masterKeys  The master keys an encrypted value must open with.
     * @param  bool  $masterGiven  Whether the master keys were given by hand.
     * @param  bool  $backupKeyGiven  Whether the backup keys were given by hand.
     * @return array{0: list<string>, 1: list<RecordedFile>} What was found, in words, and the stored files
     *                                                       it records.
     *
     * @throws BackupFailure When there is no room, the restore fails or a check does not hold.
     */
    private function restoreAndCheck(string $file, BackupKeys $keys, string $pgRestore, ?BackupRunRecord $record, Keyring $masterKeys, bool $masterGiven, bool $backupKeyGiven): array
    {
        $server = $this->databases->connection();
        if ($server->getDriverName() !== 'pgsql') {
            throw new BackupFailure('A restore is tested on a PostgreSQL server.');
        }
        $reader = new EncryptedBackupReader($file, $keys, BackupType::Database);
        $found = ['The backup of the database created at '.CarbonImmutable::instance($reader->madeAt)->format('Y-m-d H:i:s').' UTC opens with backup key version '.$reader->keyVersion.($backupKeyGiven ? ', entered manually.' : ', from the environment.')];
        $scratch = self::scratchNameFor($server->getDatabaseName());
        $connectionName = 'restoreTest_'.$scratch;
        try {
            $this->migrations->during(static fn (): bool => $server->statement('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)'));
            $this->ensureRoom($server);
            try {
                $this->migrations->during(static fn (): bool => $server->statement('CREATE DATABASE "'.$scratch.'"'));
            } catch (\Throwable $refused) {
                throw new BackupFailure('The scratch database could not be created: the database account needs the right to create databases.', 0, $refused);
            }
            try {
                $this->tools->restore($pgRestore, DatabaseAddress::of($server)->withDatabase($scratch), static fn (): ?string => $reader->next());
            } finally {
                $reader->close();
            }
            $this->config->set("database.connections.{$connectionName}", [...$server->getConfig(), 'name' => $connectionName, 'database' => $scratch]);

            $restored = $this->databases->connection($connectionName);

            return [[...$found, ...$this->check($restored, $connectionName, $record, $masterKeys, $masterGiven)], $this->storedFiles->recordsIn($restored)];
        } finally {
            $reader->close();
            $this->databases->purge($connectionName);
            $this->config->set("database.connections.{$connectionName}", null);
            $this->migrations->during(static fn (): bool => $server->statement('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)'));
        }
    }

    /**
     * Refuse a scratch copy of the live database that the database host has no room for above the disk
     * guard's margin, or whose room cannot be read: the live database shares that disk.
     *
     * @param  Connection  $server  The live database's connection.
     *
     * @throws BackupFailure When there is no room or it cannot be read.
     */
    private function ensureRoom(Connection $server): void
    {
        $measured = $this->disk->measure();
        if ($measured->freeBytes === null) {
            throw new BackupFailure("No scratch copy of the database was created, because the database host's free disk is unknown: {$measured->detail}");
        }
        $sized = $server->selectOne('SELECT pg_database_size(current_database()) AS size');
        $size = is_object($sized) && is_numeric($sized->size ?? null) ? (int) $sized->size : null;
        if ($size === null) {
            throw new BackupFailure('No scratch copy of the database was created, because the size of the live database could not be read.');
        }
        $needed = $size + $this->diskGuard->marginBytes();
        if ($measured->freeBytes <= $needed) {
            throw new BackupFailure('No scratch copy of the database was created: the database host has '.ByteSize::format($measured->freeBytes).' free, and a copy of the live database ('.ByteSize::format($size).') needs more than that above the margin of '.ByteSize::format($this->diskGuard->marginBytes()).'.');
        }
    }

    /**
     * Check the restored database: its migrations, first that it lacks none this code has, so that
     * nothing is read by names an earlier version did not have; its rows against the backup's snapshot,
     * its audit chain against the copy made with it, and a value the keyring encrypted.
     *
     * @param  Connection  $restored  The scratch database.
     * @param  string  $connectionName  Its connection's name.
     * @param  ?BackupRunRecord  $record  The backup's row.
     * @param  Keyring  $masterKeys  The master keys.
     * @param  bool  $masterGiven  Whether they were given by hand.
     * @return list<string> What was found, in words.
     *
     * @throws BackupFailure When a check does not hold.
     */
    private function check(Connection $restored, string $connectionName, ?BackupRunRecord $record, Keyring $masterKeys, bool $masterGiven): array
    {
        $lacking = $this->earlier->lacking($restored);
        if ($lacking !== []) {
            throw new BackupFailure('The restored database lacks '.count($lacking).' of the migrations this version of the code has, the first of them '.$lacking[0].', so the backup was created by an earlier version and nothing in it was read. A backup is restored and tested with the version that created it.');
        }
        $counts = TableCounts::of($restored);
        if (($counts['migrations'] ?? 0) === 0) {
            throw new BackupFailure('The restored database has no record of its migrations.');
        }
        $found = [count($counts).' tables and '.array_sum($counts).' rows restored, '.$counts['migrations'].' migrations among them.'];
        if ($record?->tableRows !== null) {
            $differ = [];
            foreach (array_unique([...array_keys($record->tableRows), ...array_keys($counts)]) as $table) {
                if (($record->tableRows[$table] ?? null) !== ($counts[$table] ?? null)) {
                    $differ[] = $table.' ('.($record->tableRows[$table] ?? 'none').' backed up, '.($counts[$table] ?? 'none').' restored)';
                }
            }
            if ($differ !== []) {
                throw new BackupFailure('The restored database does not hold the rows the backup was created with: '.implode(', ', array_slice($differ, 0, 5)).'.');
            }
            $found[] = 'Every table holds the rows it held when the backup was created.';
        } else {
            $found[] = 'This server has no record of the rows the backup was created with, so they were not compared.';
        }

        $previous = $this->databases->getDefaultConnection();
        $this->databases->setDefaultConnection($connectionName);
        try {
            $verdict = $this->chain->verify();
        } finally {
            $this->databases->setDefaultConnection($previous);
        }
        if (! $verdict->isWhole()) {
            throw new BackupFailure("The restored audit trail does not verify: {$verdict->reason}");
        }
        $found[] = "Its audit chain of {$verdict->entriesChecked} entries verifies.";
        $copy = $record === null ? null : $this->runs->backupInBatch($record->batch, BackupType::AuditTrail);
        if ($copy?->auditLastSequence !== null) {
            if ($copy->auditLastSequence !== $verdict->entriesChecked) {
                throw new BackupFailure("The restored audit trail holds {$verdict->entriesChecked} entries, and the copy of the trail created with the backup holds {$copy->auditLastSequence}.");
            }
            $found[] = 'It ends where the copy of the trail created with it ends.';
        }
        $found[] = $this->openEncryptedValue($restored, $masterKeys, $masterGiven);

        return $found;
    }

    /**
     * Open one value the keyring encrypted in the restored database, a secret setting's or else a
     * sensitive value the audit trail kept apart, with the master keys.
     *
     * @param  Connection  $restored  The scratch database.
     * @param  Keyring  $masterKeys  The master keys.
     * @param  bool  $masterGiven  Whether they were given by hand.
     * @return string What was found, in words.
     *
     * @throws BackupFailure When the value does not open.
     */
    private function openEncryptedValue(Connection $restored, Keyring $masterKeys, bool $masterGiven): string
    {
        $setting = $restored->table('settings')->whereNotNull('encrypted_value')->orderBy('id')->value('encrypted_value');
        $sensitive = is_string($setting) ? null : $restored->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->orderBy('id')->value('encrypted_values');
        $what = is_string($setting) ? 'a secret setting' : 'a value the audit trail kept apart';
        $stored = is_string($setting) ? $setting : $sensitive;
        if (! is_string($stored)) {
            return 'It holds no value the keyring encrypted, so no master key was proven by it.';
        }
        try {
            $masterKeys->decrypt(is_string($setting) ? SettingValues::purpose() : AuditChainWriter::sensitiveValuePurpose(), $stored);
        } catch (\RuntimeException $closed) {
            throw new BackupFailure("In the restored database {$what} does not open with the master key".($masterGiven ? ' entered manually' : ' from the environment').": {$closed->getMessage()}");
        }

        return ucfirst($what).' in it opens with the master key'.($masterGiven ? ' entered manually.' : ' from the environment.');
    }

    /**
     * Take back the stored files made with the backup, read them through, and check them against the
     * files the restored database records.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  BackupKeys  $keys  The backups' keys.
     * @param  StoredBackup  $backup  The backup of the database.
     * @param  ?BackupRunRecord  $record  Its row, when this server made it.
     * @param  list<RecordedFile>  $recorded  The files the restored database records.
     * @param  string  $batch  The test.
     * @param  list<string>  $files  The files taken back, to remove; this one is added.
     * @return string What was found, in words.
     *
     * @throws BackupFailure When none was made with it while the database records files, the temporary
     *                       folder has no room to take it back, it does not read, or it does not hold them.
     */
    private function checkStoredFiles(ChosenDestination $destination, BackupKeys $keys, StoredBackup $backup, ?BackupRunRecord $record, array $recorded, string $batch, array &$files): string
    {
        $made = $this->library->madeWith($destination, $backup, $record, BackupType::StoredFiles);
        if ($made === null) {
            if ($recorded === []) {
                return 'It records no stored file, and none was backed up with it.';
            }

            throw new BackupFailure('The restored database records '.count($recorded).' stored files, and no backup of their bytes was created with it, so a restore would bring back none of them.');
        }
        [$kept, $keptRecord] = $made;
        $noRoom = $this->room->shortfall($kept->sizeBytes, 'the stored files');
        if ($noRoom !== null) {
            throw new BackupFailure($noRoom.' The backup is '.$kept->name.'.');
        }
        $file = $files[] = $this->work->temporaryFile('restoreTest', $batch, 'storedFiles');
        $this->library->takeBack($destination, $kept, $keptRecord, $file);
        $reader = new EncryptedBackupReader($file, $keys, BackupType::StoredFiles);
        try {
            $checked = $this->storedFiles->check($recorded, new FileArchiveReader(static fn (): ?string => $reader->next()));
        } catch (\UnexpectedValueException $unreadable) {
            throw new BackupFailure($unreadable->getMessage().' The backup is '.$kept->name.'.');
        } finally {
            $reader->close();
        }
        unlink($file);
        if ($checked['problems'] !== []) {
            throw new BackupFailure(implode(' ', $checked['problems']).' The backup is '.$kept->name.'.');
        }

        return "The stored files created with it hold all {$checked['whole']} of the files it records whole.";
    }

    /**
     * Take back every copy of the audit trail the destination keeps, read each through, and check that
     * the server's trail still holds the last entry of each.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  BackupKeys  $keys  The backups' keys.
     * @param  string  $batch  The test.
     * @param  list<string>  $files  The files taken back, to remove; these are added.
     * @return string What was found, in words.
     *
     * @throws BackupFailure When a copy does not read or the trail no longer holds its last entry.
     */
    private function checkAuditCopies(ChosenDestination $destination, BackupKeys $keys, string $batch, array &$files): string
    {
        $copies = $this->library->allOf($destination, BackupType::AuditTrail);
        if ($copies === []) {
            return 'There is no copy of the audit trail to compare the trail with.';
        }
        foreach ($copies as $position => [$copy, $record]) {
            $file = $files[] = $this->work->temporaryFile('restoreTest', $batch, 'auditTrail'.$position);
            $this->library->takeBack($destination, $copy, $record, $file);
            $reader = new EncryptedBackupReader($file, $keys, BackupType::AuditTrail);
            try {
                $tail = $this->auditCopies->tailOf($reader);
            } finally {
                $reader->close();
            }
            unlink($file);
            $problem = $this->auditCopies->checkAgainstTrail($tail['lastSequence'], $tail['lastFingerprint']);
            if ($problem !== null) {
                throw new BackupFailure("{$problem} The copy is {$copy->name}.");
            }
        }

        return 'The audit trail still holds the last entry of every copy of it the destination keeps ('.count($copies).').';
    }

    /**
     * Record the test, and report it when it failed: logged first, so a fault of the database itself
     * still reaches the system faults queue; a row that cannot then be written is logged too.
     *
     * @param  string  $batch  The test.
     * @param  \DateTimeImmutable  $startedAt  When it started.
     * @param  ?PublicId  $forPerson  Who asked for it.
     * @param  ?ChosenDestination  $destination  The destination, when one was found.
     * @param  ?StoredBackup  $backup  The backup, when one was chosen.
     * @param  BackupOutcome  $outcome  How it ended.
     * @param  string  $detail  What it found, or what went wrong.
     * @param  ?\Throwable  $unexpected  What was thrown, when it was not a failure the test describes.
     */
    private function record(string $batch, \DateTimeImmutable $startedAt, ?PublicId $forPerson, ?ChosenDestination $destination, ?StoredBackup $backup, BackupOutcome $outcome, string $detail, ?\Throwable $unexpected = null): BackupRunRecord
    {
        $record = new BackupRunRecord(
            batch: $batch,
            type: BackupRunType::RestoreTest,
            contents: BackupType::Database,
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
            $this->log->error('A restore test failed', ['batch' => $batch, 'backup' => $backup?->name, 'reason' => $detail, ...($unexpected === null ? [] : ['exception' => $unexpected])]);
        } else {
            $this->log->info('A restore was tested', ['batch' => $batch, 'backup' => $backup?->name]);
        }
        try {
            $this->runs->record($record);
        } catch (\Throwable $notRecorded) {
            $this->log->error('A restore test could not be recorded', ['batch' => $batch, 'exception' => $notRecorded]);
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
