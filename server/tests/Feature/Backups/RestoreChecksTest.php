<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\StoredBackup;
use App\Contracts\OperatorFacts;
use App\Contracts\RandomSource;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Integrations\BackupType;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WriteGuard;
use App\Services\Backups\BackupDestinations;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\BackupRuns;
use App\Services\Backups\BackupStatus;
use App\Services\Backups\RestoreTester;
use App\Support\Backups\BackupKey;
use App\Support\Backups\ChosenDestination;
use App\Support\Backups\EncryptedBackupWriter;
use App\Support\Backups\RestoreKeys;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedOperatorFacts;

/**
 * What the restore test checks in the restored database and at the destination (docs/design.md OPS-30,
 * OPS-35, AUD-6): the restored trail is the one backed up, not the live one, and ends where the copy made
 * with it ends; every copy of the trail the destination keeps is compared with the trail; a value the
 * keyring encrypted opens with the master key; after the trail is emptied the next backup is the first, and
 * a copy made before is refused until it is removed; and keys given by hand, typed or from a file, are the ones
 * proven.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RestoreChecksTest extends BackupsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->writeAuditedThing();
    }

    public function test_the_restored_trail_is_the_one_backed_up_and_ends_where_its_copy_ends(): void
    {
        $backup = $this->app->make(BackupMaker::class)->run();
        $copy = $this->app->make(BackupRuns::class)->backupInBatch($backup->batch, BackupType::AuditTrail);
        $this->writeAuditedThing();

        $test = $this->app->make(RestoreTester::class)->test();

        $this->assertNotNull($copy?->auditLastSequence);
        $this->assertGreaterThan($copy->auditLastSequence, (int) DB::table(WriteGuard::AUDIT_ENTRIES)->max('sequence'), 'The live trail has moved on since the backup.');
        $this->assertSame(BackupOutcome::Succeeded, $test->outcome, (string) $test->detail);
        $this->assertStringContainsString("Its audit chain of {$copy->auditLastSequence} entries verifies. It ends where the copy of the trail created with it ends.", (string) $test->detail);
    }

    public function test_a_copy_of_the_trail_whose_last_entry_the_trail_lacks_fails_the_test(): void
    {
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        $place = (int) DB::table(WriteGuard::AUDIT_ENTRIES)->max('sequence') + 1000;
        $crafted = $this->storeAuditCopy('{"sequence":'.$place.',"fingerprint":"'.str_repeat('b', 64).'"}'."\n");

        $test = $this->app->make(RestoreTester::class)->test();

        $this->assertSame(BackupOutcome::Failed, $test->outcome);
        $this->assertSame("The audit trail no longer holds the entry at place {$place}, the last one its copy holds: entries were removed from its end. The copy is {$crafted->name}.", $test->detail);
        $this->assertSame([], $this->scratchDatabases());
        $this->assertSame([], $this->temporaryBackupFiles());
    }

    public function test_after_the_trail_is_emptied_the_next_backup_is_the_first_and_a_copy_made_before_is_refused_until_removed(): void
    {
        $before = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $before->outcome, (string) $before->detail);
        $earlier = $this->app->make(BackupRuns::class)->backupInBatch($before->batch, BackupType::AuditTrail);
        $this->assertNotNull($earlier?->name);
        $this->travel(1)->minutes();

        $this->app->make(MigrationWindow::class)->during(static fn (): mixed => (require base_path('database/migrations/2026_11_29_900701_empty_the_audit_trail.php'))->up());
        $this->assertSame(0, DB::table('backup_runs')->count(), 'No record of a run made before is kept.');
        $empty = $this->app->make(BackupStatus::class)->now();
        $this->assertSame([null, null], [$empty->lastGoodBackup, $empty->lastRestoreTest]);
        $this->writeAuditedThing();
        $after = $this->app->make(BackupMaker::class)->run();
        $refused = $this->app->make(RestoreTester::class)->test();
        $this->assertTrue(unlink($this->folder.'/'.$earlier->name));
        $passed = $this->app->make(RestoreTester::class)->test();

        $this->assertSame(BackupOutcome::Succeeded, $after->outcome, (string) $after->detail);
        $this->assertSame(BackupOutcome::Failed, $refused->outcome, (string) $refused->detail);
        $this->assertStringEndsWith("The copy is {$earlier->name}.", (string) $refused->detail);
        $this->assertSame(BackupOutcome::Succeeded, $passed->outcome, (string) $passed->detail);
        $this->assertStringContainsString('The audit trail still holds the last entry of every copy of it the destination keeps (1).', (string) $passed->detail);
    }

    #[Group('slow')]
    public function test_keys_given_by_hand_are_the_ones_proven_and_a_master_key_that_does_not_open_a_value_fails(): void
    {
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        $random = $this->app->make(RandomSource::class);
        $master = config('app.keyring.master_key');
        $this->assertIsString($master);

        $proven = $this->app->make(RestoreTester::class)->test(null, null, RestoreKeys::fromText($this->keyText, $master, $random));
        $wrongMaster = $this->app->make(RestoreTester::class)->test(null, null, RestoreKeys::fromText(null, '1:'.bin2hex(random_bytes(32)), $random));
        $environment = $this->app->make(RestoreTester::class)->test();

        $this->assertSame(BackupOutcome::Succeeded, $proven->outcome, (string) $proven->detail);
        $this->assertStringContainsString('opens with backup key version 1, entered manually.', (string) $proven->detail);
        $this->assertStringContainsString(' in it opens with the master key entered manually.', (string) $proven->detail);
        $this->assertSame(BackupOutcome::Failed, $wrongMaster->outcome);
        $this->assertStringContainsString('does not open with the master key entered manually: The value does not decrypt', (string) $wrongMaster->detail);
        $this->assertSame(BackupOutcome::Succeeded, $environment->outcome, (string) $environment->detail);
        $this->assertStringContainsString(' in it opens with the master key from the environment.', (string) $environment->detail);
        $this->assertSame([], $this->scratchDatabases());
    }

    public function test_the_command_takes_the_keys_from_a_file_or_asks_for_them(): void
    {
        $this->app->make(BackupMaker::class)->run();
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $master = config('app.keyring.master_key');
        $this->assertIsString($master);
        $file = sys_get_temp_dir().'/keys-'.bin2hex(random_bytes(6));
        file_put_contents($file, "# the sealed copies\nMH_BACKUP_KEY={$this->keyText}\n\nMH_ENCRYPTION_KEY=\"{$master}\"\n");
        $wrongFile = sys_get_temp_dir().'/keys-'.bin2hex(random_bytes(6));
        file_put_contents($wrongFile, "MH_DB_PASSWORD=whatever\n");

        [$fromFileCode, $fromFile] = $this->runCommand('mh:backup:restore-test', ['--keys-from' => $file]);
        [$askedCode, $asked] = $this->runCommand('mh:backup:restore-test', ['--ask-keys' => true], "{$this->keyText}\n\n");
        [$wrongCode, $wrong] = $this->runCommand('mh:backup:restore-test', ['--keys-from' => $wrongFile]);

        $this->assertSame(0, $fromFileCode, $fromFile);
        $this->assertStringContainsString('entered manually.', $fromFile);
        $this->assertStringContainsString('in it opens with the master key entered manually.', $fromFile);
        $this->assertSame(0, $askedCode, $asked);
        $this->assertStringContainsString('opens with backup key version 1, entered manually.', $asked);
        $this->assertStringContainsString('in it opens with the master key from the environment.', $asked);
        $this->assertSame(1, $wrongCode);
        $this->assertStringContainsString('Line 1 of the file of keys is not one of', $wrong);
        $this->assertStringNotContainsString(substr($this->keyText, 2), $fromFile.$asked);
    }

    /**
     * Make an audited change, which writes an entry and a value kept apart.
     */
    private function writeAuditedThing(): void
    {
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => Things::create(['name' => 'backed up', 'contact_email' => 'someone@example.org'])));
    }

    /**
     * Store a copy of the audit trail at the test's destination, as a backup run would.
     *
     * @param  string  $lines  What the copy holds.
     */
    private function storeAuditCopy(string $lines): StoredBackup
    {
        $this->travel(1)->minutes();
        $key = BackupKey::fromText($this->keyText);
        $path = sys_get_temp_dir().'/craftedCopy-'.bin2hex(random_bytes(6));
        $writer = new EncryptedBackupWriter($path, $key, BackupType::AuditTrail, CarbonImmutable::now()->toDateTimeImmutable());
        $writer->write($lines);
        $file = $writer->finish();
        $destination = $this->app->make(BackupDestinations::class)->current();
        $this->assertInstanceOf(ChosenDestination::class, $destination);
        $stored = $destination->destination->store(new BackupObject('auditTrail-crafted-'.bin2hex(random_bytes(4)).'.mhbk', BackupType::AuditTrail, $path, $file['sizeBytes'], $file['sha256']));
        $this->assertInstanceOf(StoredBackup::class, $stored);
        unlink($path);

        return $stored;
    }
}
