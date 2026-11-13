<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunKind;
use App\Enums\Integrations\BackupKind;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use App\Support\Backups\BackupFailure;
use App\Support\Backups\BackupKey;
use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\ChosenDestination;
use App\Support\Backups\DatabaseAddress;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\Backups\PostgresTools;
use App\Support\Backups\TableCounts;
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
 * The tested restore (docs/design.md OPS-35, OPS-30, AUD-6): a backup taken back from the destination,
 * decrypted with the backups' key, restored into a scratch database of its own and checked there.
 *
 * The backup is the newest good one of the database sent to the destination, or the one named. Its file
 * must match the SHA-256 recorded when it was made (or, for one this server has no row of, the one the
 * destination lists), and it is decrypted as a stream straight into `pg_restore`. In the scratch database the migrations must be
 * there, every table must hold the rows it held in the backup's own snapshot, and the audit trail's chain
 * must verify. Then the newest copy of the audit trail is taken back too and read through, and the
 * server's trail must still hold its last entry, so entries removed from the end of the trail show.
 *
 * The scratch database is made and dropped by the tester itself, whatever happens, and so are the files
 * it takes back into the temporary folder: a test leaves nothing behind. Each test is a row of
 * `backup_runs`; one that fails is also logged at error, which reaches the system faults queue.
 */
final readonly class RestoreTester
{
    /** The prefix of every scratch database's name. */
    public const string SCRATCH_PREFIX = 'mh_restoretest_';

    /**
     * @param  BackupDestinations  $destinations  Where the backups are.
     * @param  BackupKeySource  $keys  The backups' key.
     * @param  PostgresTools  $tools  `pg_restore`.
     * @param  BackupRuns  $runs  The record of runs.
     * @param  AuditTrailCopies  $auditCopies  Reads a copy of the audit trail.
     * @param  AuditChainVerifier  $chain  Walks a trail's chain.
     * @param  DatabaseManager  $databases  The connections, the scratch one among them while it exists.
     * @param  Repository  $config  Where the scratch connection's settings are put.
     * @param  MigrationWindow  $migrations  Lets the two schema statements through: making and dropping
     *                                       the scratch database.
     * @param  PublicIdGenerator  $ids  The test's batch and the scratch database's name.
     * @param  ClockInterface  $clock  When.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private BackupDestinations $destinations,
        private BackupKeySource $keys,
        private PostgresTools $tools,
        private BackupRuns $runs,
        private AuditTrailCopies $auditCopies,
        private AuditChainVerifier $chain,
        private DatabaseManager $databases,
        private Repository $config,
        private MigrationWindow $migrations,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Test a restore now.
     *
     * @param  ?string  $name  The backup to restore; the newest good one when null.
     * @param  ?PublicId  $forPerson  The person it is made for, when a person asked for it.
     * @return BackupRunRecord The test's row, as recorded: its outcome says whether the restore held.
     */
    public function test(?string $name = null, ?PublicId $forPerson = null): BackupRunRecord
    {
        $batch = $this->ids->next()->value;
        $startedAt = $this->now();
        $files = [];
        $chosen = null;
        $backup = null;
        try {
            $destination = $this->destinations->current();
            $key = $this->keys->key();
            $pgRestore = $this->tools->find('pg_restore');
            foreach ([$destination, $key, $pgRestore] as $answer) {
                if ($answer instanceof Refusal) {
                    throw new BackupFailure($answer->message);
                }
            }
            /** @var ChosenDestination $destination */
            /** @var BackupKey $key */
            /** @var string $pgRestore */
            if (! $destination->givesBack) {
                throw new BackupFailure("The destination {$destination->name} does not give backups back, so no restore can be tested from it.");
            }
            $chosen = $destination;
            [$backup, $record] = $this->choose($destination, $name);
            $file = $files[] = $this->temporaryFile($batch, 'database');
            $this->takeBack($destination, $backup, $record->sha256 ?? $backup->sha256, $file);
            $found = $this->restoreAndCheck($file, $key, $pgRestore, $record);
            $found[] = $this->checkAuditCopy($destination, $key, $batch, $files);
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
        }

        return $this->record($batch, $startedAt, $forPerson, $chosen, $backup, BackupOutcome::Succeeded, implode(' ', $found));
    }

    /**
     * The backup to restore, and its row when this server made it.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  ?string  $name  The one named, or null for the newest.
     * @return array{0: StoredBackup, 1: ?BackupRunRecord}
     *
     * @throws BackupFailure When there is none, or the one named is not a backup of the database.
     */
    private function choose(ChosenDestination $destination, ?string $name): array
    {
        $record = $name === null ? $this->runs->lastGood(BackupKind::Database, $destination->name) : $this->runs->backupNamed($name, $destination->name);
        if ($record !== null && $record->contents !== BackupKind::Database) {
            throw new BackupFailure("The backup {$name} holds the audit trail, not the database.");
        }
        $stored = $record?->stored();
        if ($stored !== null) {
            return [$stored, $record];
        }
        if ($destination->lists) {
            $held = $destination->destination->stored();
            if ($held instanceof Refusal) {
                throw new BackupFailure("The destination {$destination->name} could not list its backups: {$held->message}");
            }
            foreach ($held as $one) {
                if ($one->kind === BackupKind::Database && ($name === null || $one->name === $name)) {
                    return [$one, null];
                }
            }
        }

        throw new BackupFailure($name === null ? 'There is no backup of the database to restore.' : "There is no backup named {$name} to restore.");
    }

    /**
     * Take a backup back from the destination into the temporary folder, and check it against the
     * SHA-256 it should have.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  StoredBackup  $backup  The backup.
     * @param  string  $expectedSha256  The SHA-256 it was made with.
     * @param  string  $file  The file to write, which the caller removes.
     *
     * @throws BackupFailure When the destination does not give it back, or it does not match.
     */
    private function takeBack(ChosenDestination $destination, StoredBackup $backup, string $expectedSha256, string $file): void
    {
        $given = $destination->destination->giveBack($backup, $file);
        if ($given instanceof Refusal) {
            throw new BackupFailure("The destination {$destination->name} did not give the backup {$backup->name} back: {$given->message}");
        }
        if (! is_file($file) || ! hash_equals($expectedSha256, (string) hash_file('sha256', $file))) {
            throw new BackupFailure("The backup {$backup->name} as the destination gave it back does not match the digest recorded when it was made: it was changed or damaged.");
        }
    }

    /**
     * A file in the temporary folder for one backup taken back, not made yet.
     *
     * @param  string  $batch  The test.
     * @param  string  $kind  What it holds.
     */
    private function temporaryFile(string $batch, string $kind): string
    {
        return sys_get_temp_dir().'/restoreTest-'.$batch.'-'.$kind.'.mhbk';
    }

    /**
     * Restore the dump into a scratch database, check it there, and drop the database.
     *
     * @param  string  $file  The encrypted dump.
     * @param  BackupKey  $key  The backups' key.
     * @param  string  $pgRestore  The tool.
     * @param  ?BackupRunRecord  $record  The backup's row, with the counts of its snapshot.
     * @return list<string> What was found, in words.
     *
     * @throws BackupFailure When the restore fails or a check does not hold.
     */
    private function restoreAndCheck(string $file, BackupKey $key, string $pgRestore, ?BackupRunRecord $record): array
    {
        $server = $this->databases->connection();
        if ($server->getDriverName() !== 'pgsql') {
            throw new BackupFailure('A restore is tested on a PostgreSQL server.');
        }
        $scratch = self::SCRATCH_PREFIX.strtolower($this->ids->next()->value);
        $connectionName = 'restoreTest_'.$scratch;
        try {
            $this->migrations->during(static fn (): bool => $server->statement('CREATE DATABASE "'.$scratch.'"'));
        } catch (\Throwable $refused) {
            throw new BackupFailure('The scratch database could not be made: the database account needs the right to create databases.', 0, $refused);
        }
        try {
            $reader = new EncryptedBackupReader($file, $key);
            try {
                $this->tools->restore($pgRestore, DatabaseAddress::of($server)->withDatabase($scratch), static fn (): ?string => $reader->next());
            } finally {
                $reader->close();
            }
            $this->config->set("database.connections.{$connectionName}", [...$server->getConfig(), 'name' => $connectionName, 'database' => $scratch]);

            return $this->check($this->databases->connection($connectionName), $connectionName, $record);
        } finally {
            $this->databases->purge($connectionName);
            $this->config->set("database.connections.{$connectionName}", null);
            $this->migrations->during(static fn (): bool => $server->statement('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)'));
        }
    }

    /**
     * Check the restored database: its migrations, its rows against the backup's snapshot, its audit
     * chain.
     *
     * @param  Connection  $restored  The scratch database.
     * @param  string  $connectionName  Its connection's name.
     * @param  ?BackupRunRecord  $record  The backup's row.
     * @return list<string> What was found, in words.
     *
     * @throws BackupFailure When a check does not hold.
     */
    private function check(Connection $restored, string $connectionName, ?BackupRunRecord $record): array
    {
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
                throw new BackupFailure('The restored database does not hold the rows the backup was made with: '.implode(', ', array_slice($differ, 0, 5)).'.');
            }
            $found[] = 'Every table holds the rows it held when the backup was made.';
        } else {
            $found[] = 'This server has no record of the rows the backup was made with, so they were not compared.';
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

        return $found;
    }

    /**
     * Take the newest copy of the audit trail back, read it through, and check that the server's trail
     * still holds its last entry.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  BackupKey  $key  The backups' key.
     * @param  string  $batch  The test.
     * @param  list<string>  $files  The files taken back, to remove; this one is added.
     * @return string What was found, in words.
     *
     * @throws BackupFailure When the copy does not read or the trail no longer holds its last entry.
     */
    private function checkAuditCopy(ChosenDestination $destination, BackupKey $key, string $batch, array &$files): string
    {
        $record = $this->runs->lastGood(BackupKind::AuditTrail, $destination->name);
        $stored = $record?->stored();
        if ($record === null || $stored === null) {
            return 'There is no copy of the audit trail to compare the trail with.';
        }
        $file = $files[] = $this->temporaryFile($batch, 'auditTrail');
        $this->takeBack($destination, $stored, (string) $record->sha256, $file);
        $reader = new EncryptedBackupReader($file, $key);
        try {
            $tail = $this->auditCopies->tailOf($reader);
        } finally {
            $reader->close();
        }
        $problem = $this->auditCopies->checkAgainstTrail($tail['lastSequence'], $tail['lastFingerprint']);
        if ($problem !== null) {
            throw new BackupFailure($problem);
        }

        return "The audit trail still holds the last of the {$tail['entries']} entries its newest copy holds.";
    }

    /**
     * Record the test, and report it when it failed.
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
            kind: BackupRunKind::RestoreTest,
            contents: BackupKind::Database,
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
        $this->runs->record($record);
        if ($outcome === BackupOutcome::Failed) {
            $this->log->error('A restore test failed', ['batch' => $batch, 'backup' => $backup?->name, 'reason' => $detail, ...($unexpected === null ? [] : ['exception' => $unexpected])]);
        } else {
            $this->log->info('A restore was tested', ['batch' => $batch, 'backup' => $backup?->name]);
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
