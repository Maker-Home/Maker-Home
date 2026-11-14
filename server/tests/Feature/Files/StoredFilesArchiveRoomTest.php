<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Integrations\BackupKind;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\BackupRestorer;
use App\Services\Backups\RestoreTester;
use App\Services\Backups\TemporaryRoom;
use App\Services\Database\DiskGuard;
use App\Support\Backups\EncryptedBackupReader;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Backups\BackupsTestCase;

/**
 * The archive of the stored files is written in the temporary folder, on the server's own disk beside
 * the database's (docs/design.md OPS-3), only where that folder has room for it above the disk guard's
 * margin: without it the night's backup still stores the database and the audit trail, and records the
 * stored files alone as failed, saying why; and neither a restore of the files nor a restore test takes
 * the archive back there without that room.
 */
final class StoredFilesArchiveRoomTest extends BackupsTestCase
{
    public function test_a_backup_with_no_room_for_the_files_archive_stores_the_database_and_fails_that_step_alone(): void
    {
        $this->roomOf(0.0);

        $backup = $this->app->make(BackupMaker::class)->run();

        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, 'The database is backed up whatever the files need.');
        $rows = DB::table('backup_runs')->where('batch', $backup->batch)->pluck('outcome', 'contents')->all();
        $this->assertSame([BackupKind::AuditTrail->value => 'succeeded', BackupKind::Database->value => 'succeeded', BackupKind::StoredFiles->value => 'failed'], self::sorted($rows));
        $detail = (string) DB::table('backup_runs')->where('batch', $backup->batch)->where('contents', BackupKind::StoredFiles->value)->value('detail');
        $this->assertStringStartsWith('No archive of the stored files was written: it needs ', $detail);
        $this->assertTrue($this->log->has('error', 'The stored files of a backup were not backed up'), 'Logged at error, so it reaches the system faults queue.');
        $this->assertSame([], glob($this->destination.'/storedFiles-*') ?: [], 'Nothing of the files is sent.');
    }

    public function test_neither_a_restore_of_the_files_nor_a_restore_test_takes_the_archive_back_without_room(): void
    {
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome);
        $this->roomOf(0.0);

        $restored = $this->app->make(BackupRestorer::class)->restoreFiles((string) $backup->name, null, static function (EncryptedBackupReader $reader, StoredBackup $stored): void {});
        $tested = $this->app->make(RestoreTester::class)->test((string) $backup->name);

        $this->assertSame(BackupOutcome::Failed, $restored->outcome);
        $this->assertStringStartsWith('No archive of the stored files was written: it needs ', (string) $restored->detail);
        $this->assertSame(BackupOutcome::Failed, $tested->outcome);
        $this->assertStringContainsString('No archive of the stored files was written: it needs ', (string) $tested->detail);
    }

    /**
     * Give the temporary folder some free bytes, as the backup work sees them.
     *
     * @param  float  $free  The free bytes.
     */
    private function roomOf(float $free): void
    {
        $this->app->instance(TemporaryRoom::class, new TemporaryRoom($this->app->make(DiskGuard::class), static fn (string $folder): float => $free));
        foreach ([BackupMaker::class, RestoreTester::class, BackupRestorer::class] as $made) {
            $this->app->forgetInstance($made);
        }
    }

    /**
     * A map in order of its keys.
     *
     * @param  array<array-key, mixed>  $map  The map.
     * @return array<array-key, mixed>
     */
    private static function sorted(array $map): array
    {
        ksort($map);

        return $map;
    }
}
