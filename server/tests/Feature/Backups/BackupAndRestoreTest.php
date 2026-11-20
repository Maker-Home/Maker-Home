<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunType;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\BackupType;
use App\Services\Audit\WriteGuard;
use App\Services\Backups\AuditTrailCopies;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\RestoreTester;
use App\Support\Backups\BackupSettings;
use App\Support\Backups\EncryptedBackupFile;
use App\Support\Backups\PostgresTools;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Plugins\FolderBackup\FolderBackupDestination;
use Tests\ApiTestCase;

/**
 * A backup made, sent to the folder destination, taken back, decrypted and restored into a scratch
 * database (docs/design.md OPS-3, OPS-30, OPS-34, OPS-35, AUD-6): what was restored holds the rows the
 * backup was made with and an audit chain that verifies; a file changed at the destination fails its
 * digest; another key fails plainly; nothing is left behind; and a backup that fails is recorded and
 * reported.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class BackupAndRestoreTest extends BackupsTestCase
{
    #[Group('slow')]
    public function test_a_backup_is_encrypted_at_the_destination_and_restores_into_a_scratch_database_with_the_same_rows(): void
    {
        $forPerson = $this->ids->next();
        $tablesBefore = count(DB::select('SELECT tablename FROM pg_tables WHERE schemaname = current_schema()'));

        $backup = $this->app->make(BackupMaker::class)->run($forPerson);

        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        $this->assertSame([BackupRunType::Backup, BackupType::Database, $this->destination, $forPerson->value], [$backup->type, $backup->contents, $backup->destination, $backup->forPersonId]);
        $this->assertNotNull($backup->tableRows);
        $this->assertCount($tablesBefore, $backup->tableRows);
        $this->assertGreaterThan(0, $backup->tableRows['migrations']);
        $files = $this->folderFiles();
        $this->assertCount(6, $files, 'The database, the audit copy and the stored files, each beside its description.');
        foreach ([$backup->name, $this->auditCopyName($backup->batch)] as $name) {
            $this->assertIsString($name);
            $bytes = (string) file_get_contents($this->folder.'/'.$name);
            $this->assertStringStartsWith(EncryptedBackupFile::MAGIC, $bytes);
            $this->assertStringNotContainsString('PGDMP', $bytes, 'No part of the dump is readable at the destination.');
            $this->assertStringNotContainsString('"sequence"', $bytes, 'No part of the audit copy is readable at the destination.');
        }
        $this->assertSame(hash_file('sha256', $this->folder.'/'.$backup->name), $backup->sha256);

        $test = $this->app->make(RestoreTester::class)->test(null, $forPerson);

        $this->assertSame(BackupOutcome::Succeeded, $test->outcome, (string) $test->detail);
        $this->assertSame([BackupRunType::RestoreTest, $backup->name, $forPerson->value], [$test->type, $test->name, $test->forPersonId]);
        $this->assertStringContainsString('Every table holds the rows it held when the backup was created.', (string) $test->detail);
        $this->assertStringContainsString('audit chain of', (string) $test->detail);
        $this->assertStringContainsString('The audit trail still holds the last entry of every copy of it the destination keeps (1).', (string) $test->detail);
        $this->assertStringContainsString('It ends where the copy of the trail created with it ends.', (string) $test->detail);
        $this->assertStringContainsString('opens with backup key version 1, from the environment.', (string) $test->detail);
        $this->assertSame([], $this->scratchDatabases());
        $this->assertSame([], $this->temporaryBackupFiles());
    }

    public function test_a_named_backup_is_the_one_restored(): void
    {
        $maker = $this->app->make(BackupMaker::class);
        $older = $maker->run();
        $maker->run();

        $test = $this->app->make(RestoreTester::class)->test((string) $older->name);

        $this->assertSame(BackupOutcome::Succeeded, $test->outcome, (string) $test->detail);
        $this->assertSame($older->name, $test->name);
    }

    public function test_a_backup_changed_at_the_destination_fails_its_digest_and_leaves_nothing_behind(): void
    {
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        $file = $this->folder.'/'.$backup->name;
        $bytes = (string) file_get_contents($file);
        $middle = intdiv(strlen($bytes), 2);
        file_put_contents($file, substr($bytes, 0, $middle).chr(ord($bytes[$middle]) ^ 1).substr($bytes, $middle + 1));

        $test = $this->app->make(RestoreTester::class)->test();

        $this->assertSame(BackupOutcome::Failed, $test->outcome);
        $this->assertStringContainsString('does not match the digest recorded when it was created', (string) $test->detail);
        $this->assertTrue($this->log->has('error', 'A restore test failed'));
        $this->assertSame([], $this->scratchDatabases());
        $this->assertSame([], $this->temporaryBackupFiles());
    }

    public function test_a_backup_read_with_another_key_fails_plainly_and_leaves_nothing_behind(): void
    {
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);

        $this->useKey('1:'.bin2hex(random_bytes(32)));
        $sameVersion = $this->app->make(RestoreTester::class)->test();
        $this->useKey('2:'.bin2hex(random_bytes(32)));
        $otherVersion = $this->app->make(RestoreTester::class)->test();

        $this->assertSame(BackupOutcome::Failed, $sameVersion->outcome);
        $this->assertSame('The backup does not decrypt with the backup key of its version: the key is not the one it was created with, or the file was changed.', $sameVersion->detail);
        $this->assertSame(BackupOutcome::Failed, $otherVersion->outcome);
        $this->assertSame('The backup was created with version 1 of the backup key, which neither MH_BACKUP_KEY (version 2) nor MH_BACKUP_KEY_PREVIOUS holds here.', $otherVersion->detail);
        $this->assertSame([], $this->scratchDatabases());
        $this->assertSame([], $this->temporaryBackupFiles());
    }

    public function test_after_the_key_is_replaced_a_kept_backup_is_read_with_the_retired_key_and_a_new_one_is_made_with_the_new_key(): void
    {
        $retired = $this->keyText;
        $older = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $older->outcome, (string) $older->detail);

        $this->useKey('2:'.bin2hex(random_bytes(32)), $retired);
        $test = $this->app->make(RestoreTester::class)->test((string) $older->name);
        $newer = $this->app->make(BackupMaker::class)->run();

        $this->assertSame(BackupOutcome::Succeeded, $test->outcome, (string) $test->detail);
        $this->assertStringContainsString('opens with backup key version 1, from the environment.', (string) $test->detail);
        $this->assertSame(BackupOutcome::Succeeded, $newer->outcome, (string) $newer->detail);
        $this->assertSame(2, unpack('N', substr((string) file_get_contents($this->folder.'/'.$newer->name), 5, 4))[1] ?? null, 'A new backup is made with the current key.');
    }

    public function test_a_backup_that_fails_is_recorded_and_reported_and_leaves_nothing_behind(): void
    {
        $this->app->instance(PostgresTools::class, new PostgresTools([]));

        $failed = $this->app->make(BackupMaker::class)->run();

        $this->assertSame(BackupOutcome::Failed, $failed->outcome);
        $this->assertSame('pg_dump is not installed here, so no backup can be created or restored.', $failed->detail);
        $recorded = DB::table('backup_runs')->where('batch', $failed->batch)->get(['type', 'contents', 'outcome', 'name'])->map(static fn (object $row): array => (array) $row)->all();
        $this->assertSame([['type' => 'backup', 'contents' => 'database', 'outcome' => 'failed', 'name' => null]], ApiTestCase::withoutTags($recorded));
        $errors = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));
        $this->assertCount(1, $errors);
        $this->assertSame(['A backup failed', $failed->batch, $failed->detail], [$errors[0]['message'], $errors[0]['context']['batch'], $errors[0]['context']['reason']]);
        $this->assertSame([], $this->folderFiles());
        $this->assertSame([], $this->temporaryBackupFiles());
    }

    public function test_a_destination_that_is_not_in_use_fails_the_backup_by_name(): void
    {
        $this->settings->set(BackupSettings::DESTINATION, 'NoSuchDestination');

        $failed = $this->app->make(BackupMaker::class)->run();

        $this->assertSame(BackupOutcome::Failed, $failed->outcome);
        $this->assertSame('The backup destination NoSuchDestination is not installed or is off, so no backup can be created.', $failed->detail);
    }

    public function test_a_destination_that_refuses_the_backup_fails_it_and_leaves_nothing_behind(): void
    {
        unlink($this->folder.'/'.FolderBackupDestination::MARKER);

        $failed = $this->app->make(BackupMaker::class)->run();

        $this->assertSame(BackupOutcome::Failed, $failed->outcome);
        $this->assertStringContainsString("The destination {$this->destination} did not take the backup: The backup folder", (string) $failed->detail);
        $this->assertTrue($this->log->has('error', 'A backup failed'));
        $this->assertSame([], $this->temporaryBackupFiles());
    }

    public function test_the_destination_keeps_the_newest_of_each_type_the_setting_says(): void
    {
        $this->settings->set(BackupSettings::KEEP_COUNT, 2);
        $maker = $this->app->make(BackupMaker::class);
        $this->travelPastEveryRun();
        $first = $maker->run();
        $this->travel(1)->minutes();
        $second = $maker->run();
        $this->travel(1)->minutes();
        $third = $maker->run();

        $kept = array_values(array_filter($this->folderFiles(), static fn (string $file): bool => ! str_ends_with($file, '.meta.json')));
        sort($kept);
        $expected = [(string) $second->name, (string) $third->name, $this->auditCopyName($second->batch), $this->auditCopyName($third->batch), $this->storedFilesName($second->batch), $this->storedFilesName($third->batch)];
        sort($expected);

        $this->assertSame($expected, $kept);
        $this->assertFileDoesNotExist($this->folder.'/'.$first->name);
    }

    public function test_entries_removed_from_the_end_of_the_trail_show_against_its_copy(): void
    {
        $last = DB::table(WriteGuard::AUDIT_ENTRIES)->orderByDesc('sequence')->first(['sequence', 'fingerprint']);
        $copies = $this->app->make(AuditTrailCopies::class);
        $this->assertNotNull($last, 'The run has written audit entries by now.');

        $this->assertNull($copies->checkAgainstTrail((int) $last->sequence, (string) $last->fingerprint));
        $this->assertSame('The audit trail no longer holds the entry at place '.((int) $last->sequence + 1000).', the last one its copy holds: entries were removed from its end.', $copies->checkAgainstTrail((int) $last->sequence + 1000, (string) $last->fingerprint));
        $this->assertSame("The audit trail's entry at place {$last->sequence} is not the one its copy holds there.", $copies->checkAgainstTrail((int) $last->sequence, str_repeat('0', 64)));
    }

    public function test_the_key_is_in_no_log_line_no_audit_entry_no_record_and_no_answer(): void
    {
        $keyHex = substr($this->keyText, 2);
        $keyBytes = (string) hex2bin($keyHex);
        $this->travelPastEveryRun();
        $auditBefore = (int) DB::table(WriteGuard::AUDIT_ENTRIES)->max('sequence');
        $backup = $this->app->make(BackupMaker::class)->run();
        $test = $this->app->make(RestoreTester::class)->test();
        [$exitCode, $printed] = $this->runCommand('mh:backup:status');
        [, $as] = $this->person([Permission::SystemBackupView]);
        $answer = (string) $this->callOperation('GET', '/api/v1/backups/status', headers: $as)->getContent();

        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        $this->assertSame(BackupOutcome::Succeeded, $test->outcome, (string) $test->detail);
        $this->assertSame(0, $exitCode);
        $logged = var_export(array_map(static fn (array $entry): array => [$entry['message'], array_map(static fn (mixed $value): string => is_scalar($value) || $value === null ? (string) $value : get_debug_type($value), $entry['context'])], $this->log->entries()), true);
        $audit = json_encode(DB::table(WriteGuard::AUDIT_ENTRIES)->where('sequence', '>', $auditBefore)->get(), JSON_THROW_ON_ERROR);
        $records = json_encode(DB::table('backup_runs')->whereIn('batch', [$backup->batch, $test->batch])->get(), JSON_THROW_ON_ERROR);
        foreach (['log' => $logged, 'audit' => $audit, 'records' => $records, 'command' => $printed, 'answer' => $answer] as $where => $text) {
            $this->assertStringNotContainsString($keyHex, $text, "The key is not in the {$where}.");
            $this->assertStringNotContainsString(strtoupper($keyHex), $text, "The key is not in the {$where}.");
            $this->assertStringNotContainsString($keyBytes, $text, "The key is not in the {$where}.");
        }
        $this->assertStringContainsString($this->destination, $answer, 'The answer is the one that holds the backup.');
    }

    /**
     * The name of the audit copy a backup run made, from its row.
     *
     * @param  string  $batch  The run.
     */
    private function auditCopyName(string $batch): string
    {
        $name = DB::table('backup_runs')->where('batch', $batch)->where('contents', 'auditTrail')->value('name');
        $this->assertIsString($name);

        return $name;
    }

    /**
     * The name of the stored files a backup run made, from its row.
     *
     * @param  string  $batch  The run.
     */
    private function storedFilesName(string $batch): string
    {
        $name = DB::table('backup_runs')->where('batch', $batch)->where('contents', 'storedFiles')->value('name');
        $this->assertIsString($name);

        return $name;
    }
}
