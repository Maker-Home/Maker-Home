<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunType;
use App\Enums\Integrations\BackupType;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WriteGuard;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\BackupRuns;
use App\Services\Backups\BackupStatus;
use App\Services\Backups\BackupWork;
use App\Services\Backups\RestoreTester;
use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\BackupSettings;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\FixedRandomSource;

/**
 * What a backup or a restore test leaves when it fails, and what stops one (docs/design.md OPS-3, OPS-11,
 * OPS-35, AUD-6): a backup whose trail lost entries from its end since the last copy fails; a run that
 * fails removes what it had stored; a refused file makes room and is offered again; a run finding other
 * backup work in progress does nothing and says so; a restore test makes no scratch copy the database
 * host has no room for; and what a killed test left is cleared by the next.
 */
final class BackupFailuresTest extends BackupsTestCase
{
    public function test_a_backup_fails_when_the_trail_no_longer_holds_the_last_entry_of_its_last_copy(): void
    {
        $this->travelPastEveryRun();
        $last = (int) DB::table(WriteGuard::AUDIT_ENTRIES)->max('sequence');
        $moment = CarbonImmutable::now()->utc()->toDateTimeImmutable();
        $this->app->make(BackupRuns::class)->record(new BackupRunRecord(
            batch: 'earlierRun', type: BackupRunType::Backup, contents: BackupType::AuditTrail, outcome: BackupOutcome::Succeeded,
            startedAt: $moment, finishedAt: $moment, name: 'auditTrail-earlier.mhbk', destination: $this->destination,
            auditLastSequence: $last + 1000, auditLastFingerprint: str_repeat('a', 64),
        ));
        $this->travel(1)->minutes();

        $failed = $this->app->make(BackupMaker::class)->run();

        $this->assertSame(BackupOutcome::Failed, $failed->outcome);
        $this->assertSame('The audit trail no longer holds the entry at place '.($last + 1000).', the last one its copy holds: entries were removed from its end. The last good copy of it is auditTrail-earlier.mhbk.', $failed->detail);
        $this->assertSame([], $this->folderFiles());
        $this->assertTrue($this->log->has('error', 'A backup failed'));
    }

    public function test_a_run_that_fails_after_storing_removes_what_it_stored_and_makes_room_before_offering_again(): void
    {
        $this->settings->set(BackupSettings::KEEP_COUNT, 2);
        $this->travelPastEveryRun();
        $first = $this->app->make(BackupMaker::class)->run();
        $this->travel(1)->minutes();
        $second = $this->app->make(BackupMaker::class)->run();
        $this->travel(1)->minutes();
        $random = new FixedRandomSource('failingRun'.bin2hex(random_bytes(4)));
        $batchBytes = random_bytes(16);
        $random->queue($batchBytes);
        $batch = PublicId::fromBytes($batchBytes)->value;
        $stamp = CarbonImmutable::now()->utc()->format('Ymd\THis\Z');
        mkdir("{$this->folder}/auditTrail-{$stamp}-{$batch}.mhbk");
        $maker = $this->app->make(BackupMaker::class, ['ids' => new PublicIdGenerator($random)]);

        $failed = $maker->run();

        $this->assertSame([BackupOutcome::Failed, $batch], [$failed->outcome, $failed->batch]);
        $this->assertStringStartsWith("The destination {$this->destination} did not take the backup: ", (string) $failed->detail);
        $this->assertFileDoesNotExist("{$this->folder}/database-{$stamp}-{$batch}.mhbk", 'The database file the failed run stored is removed again.');
        $this->assertFileDoesNotExist("{$this->folder}/database-{$stamp}-{$batch}.mhbk.meta.json");
        $this->assertFileDoesNotExist($this->folder.'/'.$first->name, 'Room was made: the oldest was removed before the file was offered again.');
        $this->assertFileExists($this->folder.'/'.$second->name, 'One fewer than the setting keeps is kept.');
        $this->assertTrue($this->log->has('warning', 'The destination did not take a backup, so older ones are removed to make room and it is offered again'));
        $this->assertSame([], $this->temporaryBackupFiles());
        rmdir("{$this->folder}/auditTrail-{$stamp}-{$batch}.mhbk");
    }

    public function test_a_backup_or_restore_test_that_finds_other_backup_work_running_does_nothing_and_says_so(): void
    {
        $this->app->make(BackupMaker::class)->run();
        $foldersBefore = $this->folderFiles();
        $holder = $this->otherConnection();
        $holder->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [BackupWork::LOCK]);
        try {
            $backup = $this->app->make(BackupMaker::class)->run();
            $test = $this->app->make(RestoreTester::class)->test();
        } finally {
            $holder->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [BackupWork::LOCK]);
            DB::purge('lockHolder');
        }

        $this->assertSame([BackupOutcome::Failed, 'Another backup, restore or restore test is running now, so this backup was not created.'], [$backup->outcome, $backup->detail]);
        $this->assertSame([BackupOutcome::Failed, 'Another backup, restore or restore test is running now, so this test was not run.'], [$test->outcome, $test->detail]);
        $this->assertSame(1, DB::table('backup_runs')->where('batch', $backup->batch)->count());
        $this->assertSame($foldersBefore, $this->folderFiles());
        $this->assertSame(BackupOutcome::Succeeded, $this->app->make(BackupMaker::class)->run()->outcome, 'The lock is free again once its holder lets go.');
    }

    public function test_a_restore_test_makes_no_scratch_copy_the_database_host_has_no_room_for(): void
    {
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);

        $this->disk->freeBytes = null;
        $unknown = $this->app->make(RestoreTester::class)->test();
        $this->disk->freeBytes = 1024;
        $full = $this->app->make(RestoreTester::class)->test();

        $this->assertSame(BackupOutcome::Failed, $unknown->outcome);
        $this->assertSame("No scratch copy of the database was created, because the database host's free disk is unknown: the fake disk was set to unknown.", $unknown->detail);
        $this->assertSame(BackupOutcome::Failed, $full->outcome);
        $this->assertStringStartsWith('No scratch copy of the database was created: the database host has 1 KB free, and a copy of the live database (', (string) $full->detail);
        $this->assertSame([], $this->scratchDatabases());
        $this->assertSame([], $this->temporaryBackupFiles());
    }

    public function test_what_a_killed_restore_test_left_is_cleared_by_the_next(): void
    {
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        $scratch = RestoreTester::scratchNameFor(DB::connection()->getDatabaseName());
        $this->app->make(MigrationWindow::class)->during(static fn (): bool => DB::statement('CREATE DATABASE "'.$scratch.'"'));
        $leftOver = sys_get_temp_dir().'/'.BackupWork::TEMPORARY_PREFIX.'restoreTest-killed-database.mhbk';
        file_put_contents($leftOver, 'what a killed test took back');
        $this->assertSame([$scratch], $this->scratchDatabases());

        $test = $this->app->make(RestoreTester::class)->test();

        $this->assertSame(BackupOutcome::Succeeded, $test->outcome, (string) $test->detail);
        $this->assertFileDoesNotExist($leftOver);
        $this->assertSame([], $this->scratchDatabases());
        $this->assertSame([], $this->temporaryBackupFiles());
    }

    public function test_a_run_whose_rows_cannot_all_be_written_records_no_good_backup_and_keeps_none_of_its_files(): void
    {
        $this->travelPastEveryRun();
        $this->app->make(MigrationWindow::class)->during(static fn (): bool => DB::statement('ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_audit_refused_for_a_test CHECK (contents <> \'auditTrail\' OR outcome <> \'succeeded\') NOT VALID'));
        try {
            $failed = $this->app->make(BackupMaker::class)->run();
        } finally {
            $this->app->make(MigrationWindow::class)->during(static fn (): bool => DB::statement('ALTER TABLE backup_runs DROP CONSTRAINT backup_runs_audit_refused_for_a_test'));
        }
        $rows = DB::table('backup_runs')->where('batch', $failed->batch)->get(['contents', 'outcome'])->map(static fn (object $row): array => [$row->contents, $row->outcome])->all();

        $this->assertSame(BackupOutcome::Failed, $failed->outcome);
        $this->assertSame([['database', 'failed']], $rows, 'The database\'s good row is not written without the audit trail\'s, and the stored files are not backed up after a failed run.');
        $this->assertSame([], array_values(array_filter($this->folderFiles(), static fn (string $name): bool => str_contains($name, $failed->batch))), 'Neither file of the run is left at the destination, since no row records it as good.');
        $this->assertNotSame($failed->batch, $this->app->make(BackupStatus::class)->now()->lastGoodBackup?->batch, 'The status names no good backup of the run.');
    }

    public function test_a_failure_is_reported_even_when_its_row_cannot_be_written(): void
    {
        $this->settings->set(BackupSettings::DESTINATION, 'NoSuchDestination');
        $this->app->make(MigrationWindow::class)->during(static fn (): bool => DB::statement('ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_refused_for_a_test CHECK (destination IS NOT NULL OR outcome <> \'failed\') NOT VALID'));
        try {
            $failed = $this->app->make(BackupMaker::class)->run();
        } finally {
            $this->app->make(MigrationWindow::class)->during(static fn (): bool => DB::statement('ALTER TABLE backup_runs DROP CONSTRAINT backup_runs_refused_for_a_test'));
        }

        $this->assertSame(BackupOutcome::Failed, $failed->outcome);
        $this->assertSame(0, DB::table('backup_runs')->where('batch', $failed->batch)->count());
        $this->assertTrue($this->log->has('error', 'A backup failed'));
        $this->assertTrue($this->log->has('error', 'A failed backup could not be recorded'));
    }

    /**
     * A second connection to the run's database, another session, for holding a lock as another process
     * would.
     */
    private function otherConnection(): Connection
    {
        config(['database.connections.lockHolder' => [...DB::connection()->getConfig(), 'name' => 'lockHolder']]);

        return DB::connection('lockHolder');
    }
}
